<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmationRepository;

/**
 * The confirmation table in memory, with the same compare-and-swap as the SQL one.
 */
final class InMemoryWriteConfirmationRepository extends WriteConfirmationRepository
{
    /** @var array<string, array{tool: string, arguments_hash: string, id_shop: int, id_employee: int, id_token: int, used: bool, expires_at: \DateTimeImmutable}> */
    public array $rows = [];

    public int $purges = 0;

    public bool $failInsert = false;

    /** The UPDATE fails as on a lock wait timeout or a lost connection: nothing changes. */
    public bool $failMarkUsed = false;

    public function __construct()
    {
        parent::__construct(new \Db());
    }

    public function purgeExpired(\DateTimeImmutable $now): void
    {
        ++$this->purges;
        $this->rows = array_filter($this->rows, static fn (array $row): bool => $row['expires_at'] >= $now);
    }

    public function add(
        string $tokenHash,
        string $tool,
        string $argumentsHash,
        int $idShop,
        int $idEmployee,
        int $idToken,
        \DateTimeImmutable $now,
        \DateTimeImmutable $expiresAt,
    ): bool {
        if ($this->failInsert) {
            return false;
        }
        $this->rows[$tokenHash] = [
            'tool' => $tool,
            'arguments_hash' => $argumentsHash,
            'id_shop' => $idShop,
            'id_employee' => $idEmployee,
            'id_token' => $idToken,
            'used' => false,
            'expires_at' => $expiresAt,
        ];

        return true;
    }

    public function find(string $tokenHash): ?array
    {
        return $this->rows[$tokenHash] ?? null;
    }

    public function markUsed(string $tokenHash, \DateTimeImmutable $now): bool
    {
        if ($this->failMarkUsed) {
            return false;
        }
        $row = $this->rows[$tokenHash] ?? null;
        if (null === $row || $row['used'] || $row['expires_at'] <= $now) {
            return false;
        }
        $this->rows[$tokenHash]['used'] = true;

        return true;
    }
}
