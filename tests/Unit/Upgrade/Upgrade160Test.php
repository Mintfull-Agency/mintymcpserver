<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Upgrade;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/../../../upgrade/upgrade-1.6.0.php';

if (!defined('_MYSQL_ENGINE_')) {
    define('_MYSQL_ENGINE_', 'InnoDB');
}

final class Upgrade160Test extends TestCase
{
    protected function tearDown(): void
    {
        \Db::$instance = null;
    }

    public function testUpgrade_AnyShop_CreatesTheTableOfTheOrderKeys(): void
    {
        $db = new \UpgradeTestDb([]);
        \Db::$instance = $db;

        self::assertTrue(\upgrade_module_1_6_0(new \MintyMcpServer()));

        $created = array_values(array_filter($db->queries, static fn (string $sql): bool => str_contains($sql, 'mintymcpserver_order_key')));
        self::assertCount(1, $created);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS', $created[0]);
        self::assertStringContainsString('PRIMARY KEY (`id_shop`, `id_employee`, `key_hash`)', $created[0]);
        foreach ($db->queries as $sql) {
            self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS', $sql, 'The upgrade only creates missing tables.');
        }
    }

    public function testUpgrade_SqlError_StopsTheUpgrade(): void
    {
        \Db::$instance = new class ([]) extends \UpgradeTestDb {
            public function execute(string $sql, bool $useCache = true): bool
            {
                return false;
            }
        };

        self::assertFalse(\upgrade_module_1_6_0(new \MintyMcpServer()));
    }
}
