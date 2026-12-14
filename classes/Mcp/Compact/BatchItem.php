<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Compact;

/**
 * One item of a shop_run_write_batch call, as McpServer runs it: where it sits in the batch (for
 * the audit row) and whether the tool may run or only be checked.
 */
final class BatchItem
{
    /**
     * @param string $reference random reference shared by every audit row of the batch
     * @param bool $checkOnly true when the tool offers no dry_run and the batch is a dry run:
     *                        arguments and rights are checked, the handler does not run
     * @param bool $preview true when the batch is a dry run (previews or checks only): an item
     *                      that goes through is audited as AuditEntry::STATUS_PREVIEW
     */
    public function __construct(
        public readonly string $reference,
        public readonly int $position,
        public readonly int $total,
        public readonly bool $checkOnly,
        public readonly bool $preview = false,
    ) {
    }

    /**
     * Message of the audit row of this item: the batch it belongs to, then what happened.
     */
    public function auditMessage(?string $message): string
    {
        $label = sprintf('Batch %s item %d/%d', $this->reference, $this->position, $this->total);

        return null === $message || '' === $message ? $label : $label . ': ' . $message;
    }
}
