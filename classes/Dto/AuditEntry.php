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
    /** Same, for an item that did not go through: one status per outcome, 16 characters at most (column size). */
    public const STATUS_PREVIEW_DENIED = 'preview_denied';
    public const STATUS_PREVIEW_INVALID = 'preview_invalid';
    public const STATUS_PREVIEW_ERROR = 'preview_error';
    public const STATUS_PREVIEW_LIMITED = 'preview_limited';
    /** Outcome of a call => status of a dry run item with the same outcome. */
    public const PREVIEW_STATUS_OF = [
        self::STATUS_OK => self::STATUS_PREVIEW,
        self::STATUS_DENIED => self::STATUS_PREVIEW_DENIED,
        self::STATUS_INVALID => self::STATUS_PREVIEW_INVALID,
        self::STATUS_ERROR => self::STATUS_PREVIEW_ERROR,
        self::STATUS_RATE_LIMITED => self::STATUS_PREVIEW_LIMITED,
    ];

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

    /**
     * Statuses shown by a filter of the audit log: a refusal or a failure is found whether it
     * happened in a call or in a dry run, and STATUS_PREVIEW shows every item of the dry runs.
     *
     * @return list<string>
     */
    public static function statusesOfFilter(string $status): array
    {
        return match ($status) {
            self::STATUS_OK => [self::STATUS_OK],
            self::STATUS_PREVIEW => array_values(self::PREVIEW_STATUS_OF),
            default => isset(self::PREVIEW_STATUS_OF[$status]) ? [$status, self::PREVIEW_STATUS_OF[$status]] : [$status],
        };
    }
}
