<?php

declare(strict_types=1);

namespace Cmd\Reports\Services;

use Cmd\Reports\Repositories\ProspectListExportFiles;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class ProspectListCsvFiles
{
    /** A later step of one request keeps the file as the steps before made it here until it is done (Dec 10, 2026). */
    public const BACKUP_SUFFIX = '.before-step';

    private const CSV_OPTIONS = ['visibility' => 'private', 'ContentType' => 'text/csv; charset=UTF-8'];
    private const IDS_OPTIONS = ['visibility' => 'private', 'ContentType' => 'text/plain'];

    /** @var resource|null */
    private $stream = null;
    /** @var resource|null */
    private $membership = null;

    private int $rowsInFile = 0;

    private int $fileCount = 0;

    private bool $uploadAttempted = false;
    private string $campaignId;

    /** The next file opened is the one the steps before made, and this step's rows are added to it. */
    private bool $reopen = false;

    /** @var list<string> paths whose backup this step made */
    private array $backups = [];

    /**
     * @param list<string> $headers
     * @param bool $quoteAll every value in quotes and Windows line endings, like the campaign file Sam sent (Dec 4, 2026)
     * @param array{files: int, rows: int}|null $resume set on a later step of a request that reached its time limit: the
     *        files the steps before made and the rows in the last one. A file in one piece gets this step's rows added to
     *        it (Monther, Dec 10, 2026: "show one file in the history"); a split file goes on in new parts.
     */
    public function __construct(
        private FilesystemAdapter $disk,
        private string $key,
        private array $headers,
        private ?int $rowsPerFile,
        private ?string $mailerId = null,
        private ?int $campaignColumnIndex = null,
        private bool $quoteAll = false,
        private ?array $resume = null,
    ) {
        $this->fileCount = $resume['files'] ?? 0;
        $this->reopen = $resume !== null && $resume['files'] > 0 && $rowsPerFile === null;
    }

    public function write(array $row, int $prospectId): void
    {
        if ($this->stream === null) {
            $this->open();
        }
        if ($this->campaignColumnIndex !== null) {
            $row[$this->campaignColumnIndex] = $this->campaignId;
        }
        $membershipLine = $prospectId."\n";
        if (! $this->writeLine($row)
            || fwrite($this->membership, $membershipLine) !== strlen($membershipLine)) {
            throw new RuntimeException('Unable to write the prospect list.');
        }

        $this->rowsInFile++;
        if ($this->rowsInFile === $this->rowsPerFile) {
            $this->upload();
        }
    }

    public function finish(bool $allowEmpty): int
    {
        if ($allowEmpty && $this->fileCount === 0 && $this->stream === null) {
            $this->open();
        }
        if ($this->stream !== null) {
            $this->upload();
        }

        return $this->fileCount;
    }

    /** This step is done: the backups of the file the steps before made are no longer needed. Never fails the step. */
    public function commit(): void
    {
        if ($this->backups === []) {
            return;
        }
        $backups = array_map(static fn (string $path): string => $path.self::BACKUP_SUFFIX, $this->backups);
        $this->backups = [];
        try {
            $deleted = $this->disk->delete($backups);
        } catch (Throwable) {
            $deleted = false;
        }
        if (! $deleted) {
            // The file itself is complete; only a private copy of its earlier rows stays behind.
            Log::warning('Prospect list backup copy not deleted.', ['export_key' => $this->key]);
        }
    }

    /** The last person written to the request's file (its last part when split), or null when there is none. */
    public static function lastProspectId(FilesystemAdapter $disk, string $key, int $part): ?int
    {
        $campaignId = $part > 0 ? ProspectListExportFiles::find($key, $part) : null;
        if ($campaignId === null) {
            return null;
        }
        $stream = $disk->readStream(self::membershipPath($key, $campaignId));
        if (! is_resource($stream)) {
            return null;
        }
        $last = null;
        try {
            while (($line = fgets($stream)) !== false) {
                if (trim($line) !== '') {
                    $last = (int) trim($line);
                }
            }
        } finally {
            self::closeStream($stream);
        }

        return $last;
    }

    /** Removes the backups a step left behind once its own file is the one the request keeps. */
    public static function dropBackups(FilesystemAdapter $disk, string $key): void
    {
        $campaignId = ProspectListExportFiles::find($key, 1);
        $paths = [ProspectListRuns::artifact($key).self::BACKUP_SUFFIX];
        if ($campaignId !== null) {
            $paths[] = self::membershipPath($key, $campaignId).self::BACKUP_SUFFIX;
        }
        $disk->delete($paths);
    }

    public function discard(): void
    {
        if ($this->resume !== null) {
            // A later step that fails leaves the file as the steps before made it.
            if ($this->uploadAttempted || $this->backups !== []) {
                self::restoreStep($this->disk, $this->key, $this->rowsPerFile, $this->resume);
                $this->backups = [];
            }

            return;
        }
        if (! $this->uploadAttempted) {
            return;
        }
        $this->disk->deleteDirectory(ProspectListRuns::membershipDirectory($this->key));
        if ($this->rowsPerFile === null) {
            $this->disk->delete(ProspectListRuns::artifact($this->key));
        } else {
            $this->disk->deleteDirectory(ProspectListRuns::artifactDirectory($this->key));
        }
    }

    /**
     * Puts the files back as the steps before a failed later step made them: the file in one piece from its backup,
     * and any file this step started taken away.
     *
     * @param array{files: int, rows: int} $resume
     */
    public static function restoreStep(FilesystemAdapter $disk, string $key, ?int $rowsPerFile, array $resume): void
    {
        $campaignId = $rowsPerFile === null && $resume['files'] > 0 ? ProspectListExportFiles::find($key, $resume['files']) : null;
        if ($campaignId !== null) {
            $restored = false;
            foreach ([[ProspectListRuns::artifact($key), self::CSV_OPTIONS], [self::membershipPath($key, $campaignId), self::IDS_OPTIONS]] as [$path, $options]) {
                if (! $disk->exists($path.self::BACKUP_SUFFIX)) {
                    continue;
                }
                // Written back with put, as every file is: a copy on S3 would need to read the object's ACL first.
                $backup = $disk->readStream($path.self::BACKUP_SUFFIX);
                if (! is_resource($backup)) {
                    throw new RuntimeException('Unable to put back the prospect list made before this step.');
                }
                try {
                    if (! $disk->put($path, $backup, $options)) {
                        throw new RuntimeException('Unable to put back the prospect list made before this step.');
                    }
                } finally {
                    self::closeStream($backup);
                }
                $disk->delete($path.self::BACKUP_SUFFIX);
                $restored = true;
            }
            if ($restored) {
                ProspectListExportFiles::recordRows($key, $resume['files'], $resume['rows']);
            }
        }
        foreach (ProspectListExportFiles::partsAfter($key, $resume['files']) as $part => $partCampaignId) {
            $disk->delete([ProspectListRuns::artifact($key, $rowsPerFile === null ? null : $part), self::membershipPath($key, $partCampaignId)]);
        }
        ProspectListExportFiles::forgetRowsAfter($key, $resume['files']);
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            self::closeStream($this->stream);
            $this->stream = null;
        }
        if ($this->membership !== null) {
            self::closeStream($this->membership);
            $this->membership = null;
        }
    }

    /**
     * Closes a stream unless it is closed already: the S3 client closes a stream it uploaded once it lets go of it, at a
     * time PHP's garbage collector picks, so a stream handed to put may or may not be open afterwards.
     *
     * @param resource|null $stream
     */
    private static function closeStream($stream): void
    {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    private function open(): void
    {
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('Unable to create a temporary prospect list.');
        }
        $this->stream = $stream;
        $membership = tmpfile();
        if ($membership === false) {
            throw new RuntimeException('Unable to track the campaign prospect IDs.');
        }
        $this->membership = $membership;
        if ($this->reopen) {
            $this->reopen = false;
            $this->reopenLastFile();

            return;
        }
        $this->rowsInFile = 0;
        $this->campaignId = ProspectListExportFiles::reserve($this->key, $this->fileCount + 1, $this->mailerId);
        if (! $this->writeLine($this->headers)) {
            throw new RuntimeException('Unable to write the prospect list headers.');
        }
    }

    /** Starts from the file the steps before made, with its header, rows and campaign ID, after keeping a backup of it. */
    private function reopenLastFile(): void
    {
        $part = $this->fileCount;
        $campaignId = ProspectListExportFiles::find($this->key, $part);
        if ($campaignId === null) {
            throw new RuntimeException('The prospect list made before this step is missing.');
        }
        $this->campaignId = $campaignId;
        $files = [
            [ProspectListRuns::artifact($this->key), $this->stream, self::CSV_OPTIONS],
            [self::membershipPath($this->key, $campaignId), $this->membership, self::IDS_OPTIONS],
        ];
        foreach ($files as [$path, $target, $options]) {
            $expected = $this->disk->size($path);
            $previous = $this->disk->readStream($path);
            if (! is_resource($previous)) {
                throw new RuntimeException('Unable to read the prospect list made before this step.');
            }
            try {
                $copied = stream_copy_to_stream($previous, $target);
            } finally {
                self::closeStream($previous);
            }
            // A download cut short would drop rows already marked as sent, so the whole file must be there.
            if ($copied !== $expected) {
                throw new RuntimeException('The prospect list made before this step was not read in full.');
            }
            // The backup is written with put, as every file is: a copy on S3 would need to read the object's ACL first.
            // It goes up from a copy of its own, never from the file this step writes on: the S3 client closes a stream
            // it uploaded, and on Dec 10, 2026 it closed the working file under the next step's first row.
            $copy = tmpfile();
            if ($copy === false) {
                throw new RuntimeException('Unable to keep the prospect list made before this step.');
            }
            try {
                rewind($target);
                if (stream_copy_to_stream($target, $copy) !== $expected) {
                    throw new RuntimeException('Unable to keep the prospect list made before this step.');
                }
                rewind($copy);
                if (! $this->disk->put($path.self::BACKUP_SUFFIX, $copy, $options)) {
                    throw new RuntimeException('Unable to keep the prospect list made before this step.');
                }
            } finally {
                self::closeStream($copy);
            }
            $this->backups[] = $path;
            fseek($target, 0, SEEK_END);
        }
        $this->rowsInFile = $this->resume['rows'] ?? 0;
        $this->fileCount = $part - 1;
    }

    private function writeLine(array $values): bool
    {
        if (! $this->quoteAll) {
            return fputcsv($this->stream, $values, escape: '') !== false;
        }
        $line = implode(',', array_map(static fn (mixed $value): string => '"'.str_replace('"', '""', (string) $value).'"', $values))."\r\n";

        return fwrite($this->stream, $line) === strlen($line);
    }

    private function upload(): void
    {
        $part = $this->rowsPerFile === null ? null : $this->fileCount + 1;
        $path = ProspectListRuns::artifact($this->key, $part);
        rewind($this->stream);
        $this->uploadAttempted = true;
        if (! $this->disk->put($path, $this->stream, self::CSV_OPTIONS)) {
            throw new RuntimeException('Unable to store the prospect list.');
        }
        rewind($this->membership);
        $historyPath = self::membershipPath($this->key, $this->campaignId);
        if (! $this->disk->put($historyPath, $this->membership, self::IDS_OPTIONS)) {
            throw new RuntimeException('Unable to store the campaign prospect IDs.');
        }
        ProspectListExportFiles::recordRows($this->key, $this->fileCount + 1, $this->rowsInFile);
        $this->fileCount++;
        $this->close();
    }

    private static function membershipPath(string $key, string $campaignId): string
    {
        return ProspectListRuns::membershipDirectory($key).'/'.$campaignId.'.ids';
    }
}
