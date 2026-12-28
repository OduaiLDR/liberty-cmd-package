<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Support;

use Cmd\Reports\Pmod\Data\PmodWorkItem;

/** The files sent with a request. */
final class PmodAttachments
{
    /**
     * The attachments whose content is valid, non-empty base64.
     *
     * @return list<array{file_name: string, content_type: ?string, content_base64: string, bytes: int}>
     */
    public static function valid(PmodWorkItem $workItem, string $defaultName): array
    {
        $valid = [];

        foreach ($workItem->attachments as $attachment) {
            $content = $attachment['content_base64'] ?? null;
            if (!is_string($content) || $content === '') {
                continue;
            }

            $decoded = base64_decode($content, true);
            if ($decoded === false || $decoded === '') {
                continue;
            }

            $valid[] = [
                'file_name'      => (string) ($attachment['file_name'] ?? $defaultName),
                'content_type'   => isset($attachment['content_type']) ? (string) $attachment['content_type'] : null,
                'content_base64' => $content,
                'bytes'          => strlen($decoded),
            ];
        }

        return $valid;
    }

    /**
     * What results and notes may say about a file: never its content.
     *
     * @param array{file_name: string, content_type: ?string, bytes: int} $attachment
     * @return array{file_name: string, content_type: ?string, bytes: int}
     */
    public static function describe(array $attachment): array
    {
        return [
            'file_name'    => $attachment['file_name'],
            'content_type' => $attachment['content_type'],
            'bytes'        => $attachment['bytes'],
        ];
    }
}
