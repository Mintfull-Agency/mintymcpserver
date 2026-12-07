<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Upgrade;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/../../../upgrade/upgrade-1.4.0.php';

final class Upgrade140Test extends TestCase
{
    protected function tearDown(): void
    {
        \Db::$instance = null;
    }

    public function testUpgrade_AnyShop_RenamesOnlyTheOldDefaultNamesOfTheModuleTab(): void
    {
        $db = new \UpgradeTestDb([]);
        \Db::$instance = $db;

        self::assertTrue(\upgrade_module_1_4_0(new \MintyMcpServer()));

        self::assertCount(3, $db->queries);
        [$english, $french, $wording] = $db->queries;
        self::assertStringContainsString("SET tl.`name` = 'MCP server'", $english);
        self::assertStringContainsString("BINARY tl.`name` = 'MCP for Claude'", $english);
        self::assertStringContainsString("SET tl.`name` = 'Serveur MCP'", $french);
        self::assertStringContainsString("BINARY tl.`name` = 'MCP pour Claude'", $french);
        self::assertStringContainsString("SET `wording` = 'MCP server'", $wording);
        self::assertStringContainsString("BINARY `wording` = 'MCP for Claude'", $wording);
        foreach ($db->queries as $sql) {
            self::assertStringContainsString("`class_name` = 'AdminMintyMcpServer'", $sql, 'Only the module tab is touched.');
        }
    }

    public function testUpgrade_SqlError_IsLoggedAndDoesNotBlockTheUpgrade(): void
    {
        \Db::$instance = new class ([]) extends \UpgradeTestDb {
            public function execute(string $sql, bool $useCache = true): bool
            {
                $this->queries[] = $sql;

                return false;
            }
        };
        \PrestaShopLogger::$messages = [];
        // No log folder here: ModuleLogger falls back to the PHP error log, kept quiet.
        $errorLog = (string) ini_set('error_log', '/dev/null');

        try {
            self::assertTrue(\upgrade_module_1_4_0(new \MintyMcpServer()));
        } finally {
            ini_set('error_log', $errorLog);
        }

        self::assertCount(1, \Db::$instance->queries, 'Stops at the first failed query.');
        self::assertCount(1, \PrestaShopLogger::$messages);
        self::assertStringContainsString('could not be renamed', \PrestaShopLogger::$messages[0]);
    }
}
