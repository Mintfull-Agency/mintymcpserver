<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * A stored MCP token: a key created in the back office, or an OAuth connection approved by the employee.
 * Secrets are never stored, only their SHA-256 hash.
 */
final class Token
{
    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_OAUTH = 'oauth';

    /**
     * @param list<RightInterface> $scopes
     * @param list<string> $allowedIps
     */
    public function __construct(
        public readonly int $id,
        public readonly int $idEmployee,
        public readonly int $idShop,
        public readonly string $name,
        public readonly string $prefix,
        public readonly array $scopes,
        public readonly array $allowedIps,
        public readonly ?\DateTimeImmutable $expiresAt,
        public readonly ?\DateTimeImmutable $lastUsedAt,
        public readonly ?string $lastUsedIp,
        public readonly ?\DateTimeImmutable $revokedAt,
        public readonly \DateTimeImmutable $createdAt,
        public readonly ?string $employeeName = null,
        public readonly string $source = self::SOURCE_MANUAL,
        public readonly ?int $idOAuthClient = null,
        public readonly ?\DateTimeImmutable $accessExpiresAt = null,
        public readonly ?string $clientName = null,
    ) {
    }

    public function isOAuth(): bool
    {
        return self::SOURCE_OAUTH === $this->source;
    }

    /**
     * An OAuth access token lives one hour; the connection itself (expiresAt) lasts longer.
     */
    public function isAccessExpired(\DateTimeImmutable $now): bool
    {
        return $this->isOAuth() && (null === $this->accessExpiresAt || $this->accessExpiresAt <= $now);
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return null !== $this->expiresAt && $this->expiresAt <= $now;
    }

    public function isUsable(\DateTimeImmutable $now): bool
    {
        return !$this->isRevoked() && !$this->isExpired($now);
    }
}
