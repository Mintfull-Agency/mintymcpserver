<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Config;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use PHPUnit\Framework\TestCase;

final class ModuleSettingsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedValues = [];

    protected function setUp(): void
    {
        $this->savedValues = \Configuration::$values;
        $catalog = new RightCatalog();
        $catalog->register(new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the reports'), 'mymodule');
        RightCatalog::useShared($catalog);
    }

    protected function tearDown(): void
    {
        \Configuration::$values = $this->savedValues;
        RightCatalog::useShared(null);
    }

    public function testAllowedCapabilities_StoredRightsOfAnUninstalledModule_AreIgnored(): void
    {
        \Configuration::$values[ModuleSettings::KEY_CAPABILITIES] = (string) json_encode(['products.read', 'mymodule.reports.read', 'gone.right']);

        $allowed = (new ModuleSettings())->allowedCapabilities(1);

        self::assertSame(['products.read', 'mymodule.reports.read'], RightCatalog::ids($allowed));
        self::assertSame(Capability::PRODUCTS_READ, $allowed[0]);
    }

    /**
     * Upgrade path: the key is only written on install, an existing shop keeps the full list.
     */
    public function testIsCompactToolList_KeyMissing_IsOff(): void
    {
        unset(\Configuration::$values[ModuleSettings::KEY_COMPACT_TOOLS]);

        self::assertFalse((new ModuleSettings())->isCompactToolList(1));
    }

    public function testIsCompactToolList_KeySet_IsOn(): void
    {
        \Configuration::$values[ModuleSettings::KEY_COMPACT_TOOLS] = '1';

        self::assertTrue((new ModuleSettings())->isCompactToolList(1));
    }

    public function testUninstall_EverySettingStored_LeavesNoneBehind(): void
    {
        $keys = array_values(array_filter(
            (new \ReflectionClass(ModuleSettings::class))->getConstants(),
            static fn (mixed $value, string $name): bool => str_starts_with($name, 'KEY_'),
            ARRAY_FILTER_USE_BOTH
        ));
        self::assertContains(ModuleSettings::KEY_MESSAGES_DAILY_CAP, $keys);
        foreach ($keys as $key) {
            \Configuration::$values[$key] = '1';
        }

        self::assertTrue((new ModuleSettings())->uninstall());

        self::assertSame([], array_values(array_intersect($keys, array_keys(\Configuration::$values))));
    }
}
