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
     * nothing changed. Not counted as a call by the rate limit (the dry run counts once, under
     * shop_run_write_batch) but as a preview, which has its own cap: RateLimiter::isPreviewExceeded().
     */
    public const STATUS_PREVIEW = 'preview';
    /** Same, for an item the dry run refused or that failed: the message says why. */
    public const STATUS_PREVIEW_FAILED = 'preview_failed';
    /** The items of a dry run, whatever their outcome. */
    public const PREVIEW_STATUSES = [self::STATUS_PREVIEW, self::STATUS_PREVIEW_FAILED];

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
