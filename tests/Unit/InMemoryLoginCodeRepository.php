<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\OAuth\LoginCode;
use Mintfull\MintyMcpServer\OAuth\LoginCodeRepository;

/**
 * The repository with its compare-and-swap rules, in memory.
 */
final class InMemoryLoginCodeRepository extends LoginCodeRepository
{
    /** @var array<int, array{challenge: string, code: string, employee: int, shop: int, attempts: int, sends: int, expires: int, sent: int, verified: bool}> */
    public array $rows = [];
    private int $nextId = 1;

    public function __construct()
    {
    }

    public function create(string $challengeHash, string $codeHash, int $idEmployee, int $idShop, int $expiresAt, int $now): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = ['challenge' => $challengeHash, 'code' => $codeHash, 'employee' => $idEmployee, 'shop' => $idShop, 'attempts' => 0, 'sends' => 1, 'expires' => $expiresAt, 'sent' => $now, 'verified' => false];

        return $id;
    }

    public function findByChallenge(string $challengeHash): ?LoginCode
    {
        foreach ($this->rows as $id => $row) {
            if ($row['challenge'] === $challengeHash) {
                return new LoginCode($id, $row['employee'], $row['shop'], $row['code'], $row['attempts'], $row['sends'], $row['expires'], $row['sent'], $row['verified']);
            }
        }

        return null;
    }

    public function replaceCode(int $id, string $codeHash, int $expiresAt, int $now): bool
    {
        if (!isset($this->rows[$id]) || $this->rows[$id]['verified']) {
            return false;
        }
        $this->rows[$id] = ['code' => $codeHash, 'attempts' => 0, 'sends' => $this->rows[$id]['sends'] + 1, 'expires' => $expiresAt, 'sent' => $now] + $this->rows[$id];

        return true;
    }

    public function registerAttempt(int $id, int $maxAttempts): bool
    {
        if (!isset($this->rows[$id]) || $this->rows[$id]['verified'] || $this->rows[$id]['attempts'] >= $maxAttempts) {
            return false;
        }
        ++$this->rows[$id]['attempts'];

        return true;
    }

    public function markVerified(int $id, int $now): bool
    {
        if (!isset($this->rows[$id]) || $this->rows[$id]['verified']) {
            return false;
        }
        $this->rows[$id]['verified'] = true;
        $this->rows[$id]['code'] = '';

        return true;
    }

    public function delete(int $id): void
    {
        unset($this->rows[$id]);
    }

    public function countSentSince(int $idEmployee, int $since): int
    {
        $sent = 0;
        foreach ($this->rows as $row) {
            if ($row['employee'] === $idEmployee && $row['sent'] > $since) {
                $sent += $row['sends'];
            }
        }

        return $sent;
    }

    public function purgeExpired(int $now): void
    {
    }
}
