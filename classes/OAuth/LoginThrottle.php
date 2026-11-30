<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\IpMatcher;

/**
 * Brute force protection of the OAuth login form and of client registration, counted from the
 * audit log (the attempts stay visible to the administrator in the MCP audit log).
 */
class LoginThrottle
{
    public const TOOL_LOGIN = 'oauth.login';
    public const TOOL_REGISTER = 'oauth.register';

    private const WINDOW_SECONDS = 900;
    private const MAX_FAILURES_PER_ACCOUNT = 5;
    private const MAX_FAILURES_PER_IP = 20;
    private const REGISTRATION_WINDOW_SECONDS = 3600;
    private const MAX_REGISTRATIONS_PER_IP = 20;
    private const MAX_REGISTRATIONS_BEHIND_PROXY = 200;

    /**
     * Private and loopback addresses: when the client address is one of them, the shop is most likely
     * behind a reverse proxy that is not declared as trusted, and every visitor shares that address.
     */
    private const SHARED_RANGES = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '127.0.0.0/8', '100.64.0.0/10', '::1/128', 'fc00::/7'];

    public function __construct(private readonly AuditLogRepository $auditLog)
    {
    }

    /**
     * @param string $accountKey from accountKey()
     */
    public function isLoginBlocked(string $accountKey, string $ip): bool
    {
        if ($this->auditLog->countRecent(self::TOOL_LOGIN, AuditEntry::STATUS_DENIED, null, $accountKey, self::WINDOW_SECONDS) >= self::MAX_FAILURES_PER_ACCOUNT) {
            return true;
        }

        // A shared proxy address would turn the per-IP limit into a lock-out of every employee at once.
        return !self::isSharedAddress($ip)
            && $this->auditLog->countRecent(self::TOOL_LOGIN, AuditEntry::STATUS_DENIED, $ip, null, self::WINDOW_SECONDS) >= self::MAX_FAILURES_PER_IP;
    }

    public function isRegistrationBlocked(string $ip): bool
    {
        return self::isSharedAddress($ip)
            ? $this->auditLog->countRecent(self::TOOL_REGISTER, null, null, null, self::REGISTRATION_WINDOW_SECONDS) >= self::MAX_REGISTRATIONS_BEHIND_PROXY
            : $this->auditLog->countRecent(self::TOOL_REGISTER, null, $ip, null, self::REGISTRATION_WINDOW_SECONDS) >= self::MAX_REGISTRATIONS_PER_IP;
    }

    public static function isSharedAddress(string $ip): bool
    {
        return IpMatcher::matchesAny($ip, self::SHARED_RANGES);
    }

    public static function lockMinutes(): int
    {
        return (int) (self::WINDOW_SECONDS / 60);
    }

    /**
     * Key of the per-account failure budget. An existing employee is keyed by id, as resolved by the
     * database collation: "Jane@Shop.fr" and "jane@shöp.fr" log into the same account, so they must
     * share one budget. Unknown emails get a keyed digest (the email itself is never stored).
     */
    public static function accountKey(string $email, ?int $idEmployee): string
    {
        if (null !== $idEmployee) {
            return 'employee:' . $idEmployee;
        }

        $secret = defined('_COOKIE_KEY_') ? (string) constant('_COOKIE_KEY_') : 'mintymcpserver';
        $folded = mb_strtolower(trim($email));
        // Accents removed like the general_ci collation does (intl is a PrestaShop requirement).
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($folded, \Normalizer::FORM_D);
            $folded = is_string($decomposed) ? (string) preg_replace('/\p{Mn}+/u', '', $decomposed) : $folded;
        }

        return 'account:' . substr(hash_hmac('sha256', $folded, $secret), 0, 32);
    }
}
