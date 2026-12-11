<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Upgrade;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/../../../upgrade/upgrade-2.1.0.php';

if (!defined('_MYSQL_ENGINE_')) {
    // Read by sql/install.php.
    define('_MYSQL_ENGINE_', 'InnoDB');
}

final class Upgrade210Test extends TestCase
{
    /** @var array<string, mixed> */
    private array $configurationBackup = [];

    protected function setUp(): void
    {
        $this->configurationBackup = \Configuration::$values;
        \Configuration::$written = [];
    }

    protected function tearDown(): void
    {
        \Db::$instance = null;
        \Shop::$allShopIds = null;
        \Shop::$groups = [];
        \Configuration::$values = $this->configurationBackup;
        \Configuration::$written = [];
    }

    public function testUpgrade_ExistingInstall_CreatesTheTableAndKeepsTheConfirmationOffOnEveryShop(): void
    {
        $db = new \UpgradeTestDb([]);
        \Db::$instance = $db;
        \Shop::$allShopIds = [1, 2, 3];
        \Shop::$groups = [3 => 2];

        self::assertTrue(\upgrade_module_2_1_0(new \MintyMcpServer()));

        self::assertNotEmpty(array_filter($db->queries, static fn (string $sql): bool => str_contains($sql, 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_write_confirmation`')));
        self::assertSame([
            ['key' => ModuleSettings::KEY_WRITE_CONFIRMATION, 'value' => 0, 'id_shop_group' => null, 'id_shop' => null],
            ['key' => ModuleSettings::KEY_WRITE_CONFIRMATION, 'value' => 0, 'id_shop_group' => 1, 'id_shop' => 1],
            ['key' => ModuleSettings::KEY_WRITE_CONFIRMATION, 'value' => 0, 'id_shop_group' => 1, 'id_shop' => 2],
            ['key' => ModuleSettings::KEY_WRITE_CONFIRMATION, 'value' => 0, 'id_shop_group' => 2, 'id_shop' => 3],
        ], \Configuration::$written);
        self::assertFalse((new ModuleSettings())->requiresWriteConfirmation(1));
    }

    public function testRequiresWriteConfirmation_NoStoredValue_IsOff(): void
    {
        unset(\Configuration::$values[ModuleSettings::KEY_WRITE_CONFIRMATION]);

        self::assertFalse((new ModuleSettings())->requiresWriteConfirmation(1));

        \Configuration::$values[ModuleSettings::KEY_WRITE_CONFIRMATION] = '1';
        self::assertTrue((new ModuleSettings())->requiresWriteConfirmation(1));
    }
}
