<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * A revert that was refused (something changed since), or stopped half way.
 */
final class RevertFailed extends \RuntimeException
{
    /**
     * @param array{change_id: int, can_revert: bool, blocker: string|null, later_change_ids: list<int>, objects: list<array<string, mixed>>} $preview
     * @param int|null $partialChangeId what was put back before the stop, recorded as this change set
     */
    public function __construct(
        public readonly array $preview,
        public readonly ?int $partialChangeId,
        string $reason = '',
    ) {
        parent::__construct('' === $reason ? (string) ($preview['blocker'] ?? 'refused') : $reason);
    }
}
