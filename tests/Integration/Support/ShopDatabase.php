<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration\Support;

/**
 * Read access to the database of the test shop, to check what a write really did.
 *
 * Values come back as strings (NULL as null), as MariaDB stores them: the tests compare them with
 * strings, or cast them explicitly.
 */
final class ShopDatabase
{
    private readonly \PDO $pdo;

    public function __construct(string $host)
    {
        // Throwaway MariaDB container of the test run: these are not secrets.
        $this->pdo = new \PDO(sprintf('mysql:host=%s;dbname=prestashop;charset=utf8mb4', $host), 'root', 'prestashop', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_STRINGIFY_FETCHES => true,
        ]);
    }

    /**
     * @param array<int|string, scalar> $params
     *
     * @return list<array<string, string|null>>
     */
    public function rows(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        /** @var list<array<string, string|null>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }
}
