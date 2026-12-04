<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Upgrade;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/../History/fixtures.php';
require_once __DIR__ . '/../../../upgrade/upgrade-1.2.2.php';

final class Upgrade122Test extends TestCase
{
    protected function tearDown(): void
    {
        \Db::$instance = null;
    }

    public function testUpgrade_ShopOnTheEarly121BuildWithoutOwnerRef_AddsOwnerRefThenFormerOwnerRef(): void
    {
        $db = new \UpgradeTestDb([]);
        \Db::$instance = $db;
        $module = new \MintyMcpServer();

        self::assertTrue(\upgrade_module_1_2_2($module));

        $alters = $db->alters();
        self::assertCount(2, $alters);
        self::assertStringContainsString('ADD `owner_ref`', $alters[0]);
        self::assertStringContainsString('ADD `former_owner_ref`', $alters[1]);
        self::assertStringContainsString('AFTER `owner_ref`', $alters[1]);
        self::assertContains(\MintyMcpServer::HISTORY_HOOKS, $module->registered, 'The GDPR hook missing from the early build is registered.');
    }

    public function testUpgrade_ShopWithBothColumns_AltersNothing(): void
    {
        $db = new \UpgradeTestDb(['owner_ref', 'former_owner_ref']);
        \Db::$instance = $db;

        self::assertTrue(\upgrade_module_1_2_2(new \MintyMcpServer()));

        self::assertSame([], $db->alters());
    }

    public function testUpgrade_SqlErrorDuringTheRepair_ThrowsSoThatTheVersionStays(): void
    {
        \Db::$instance = new \UpgradeTestDb([], true);
        // No log folder here: ModuleLogger falls back to the PHP error log, kept quiet.
        $errorLog = (string) ini_set('error_log', '/dev/null');

        try {
            $this->expectException(\RuntimeException::class);
            \upgrade_module_1_2_2(new \MintyMcpServer());
        } finally {
            ini_set('error_log', $errorLog);
        }
    }
}
