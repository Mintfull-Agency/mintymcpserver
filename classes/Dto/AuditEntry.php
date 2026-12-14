<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

final class AuditEntry
{
    public const STATUS_OK = 'ok';
    public const STATUS_DENIED = 'denied';
    public const STATUS_INVALID = 'invalid';
    public const STATUS_ERROR = 'error';
    public const STATUS_RATE_LIMITED = 'rate_limited';
    /**
     * An item of a shop_run_write_batch dry run that went through: previewed or checked only,
     * nothing changed. Not counted by the rate limit: the preview batch counts once, under
     * shop_run_write_batch.
     */
    public const STATUS_PREVIEW = 'preview';

    public function __construct(
        public readonly ?int $idToken,
        public readonly ?int $idEmployee,
        public readonly int $idShop,
        public readonly string $tool,
        public readonly string $status,
        public readonly ?string $message,
        public readonly ?string $arguments,
        public readonly int $durationMs,
        public readonly ?string $ip,
    ) {
    }
}
