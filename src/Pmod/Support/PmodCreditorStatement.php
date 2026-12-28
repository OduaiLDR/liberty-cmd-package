<?php

declare(strict_types=1);

namespace Cmd\Reports\Pmod\Support;

use Cmd\Reports\Pmod\Contracts\PmodExecutionGateway;
use Cmd\Reports\Pmod\Data\PmodWorkItem;
use Throwable;

/** Files the creditor statement a client sends with an add or remove creditor request. */
final class PmodCreditorStatement
{
    /** Forth's system type "Statement", the same id in the LDR and Progress Law accounts (2026-12-23). */
    private const DOC_TYPE = '20';

    /**
     * Never throws: the creditor change doesn't depend on the statement. 'line' goes in the client's note.
     *
     * @return array{filed: ?bool, line: ?string, metadata: array<string, mixed>} filed is null when there was nothing to file
     */
    public static function file(PmodExecutionGateway $gateway, PmodWorkItem $workItem, bool $live): array
    {
        if ($workItem->attachments === []) {
            return ['filed' => null, 'line' => null, 'metadata' => []];
        }

        $files = PmodAttachments::valid($workItem, 'Creditor statement.pdf');
        $metadata = ['doc_type' => self::DOC_TYPE, 'files' => array_map(PmodAttachments::describe(...), $files)];

        if (!$live || $workItem->dryRun) {
            return ['filed' => null, 'line' => null, 'metadata' => ['statement' => ['result' => 'not_live'] + $metadata]];
        }

        try {
            foreach ($files as $file) {
                $gateway->uploadContactDocument($workItem, $file['content_base64'], $file['file_name'], 'Creditor statement - client portal request', self::DOC_TYPE);
            }
            $filed = $files !== [];
        } catch (Throwable) {
            // The gateway logged the cause.
            $filed = false;
        }

        return [
            'filed'    => $filed,
            'line'     => $filed
                ? 'Statement: Uploaded (' . implode(', ', array_column($files, 'file_name')) . ')'
                : 'Statement: Received, our team still has to add it to the documents',
            'metadata' => ['statement' => ['result' => $filed ? 'filed' : 'failed'] + $metadata],
        ];
    }
}
