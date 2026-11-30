<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;

/**
 * Sliding one-minute window on tool calls, counted from the audit log.
 */
class RateLimiter
{
    public function __construct(
        private readonly AuditLogRepository $auditLog,
        private readonly ModuleSettings $settings,
    ) {
    }

    public function isExceeded(int $idToken, int $idShop): bool
    {
        return $this->auditLog->countRecentForToken($idToken, 60) >= $this->settings->rateLimitPerMinute($idShop);
    }
}
