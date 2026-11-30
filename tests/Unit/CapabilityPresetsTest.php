<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\DenialReason;
use PHPUnit\Framework\TestCase;

final class CapabilityPresetsTest extends TestCase
{
    public function testPresets_ReadPreset_HasNoWriteRight(): void
    {
        foreach (Capability::presets()['read'] as $capability) {
            self::assertFalse($capability->isWrite(), $capability->value);
        }
    }

    public function testPresets_CatalogPreset_NeverWritesCustomersOrdersNorUnmasksPersonalData(): void
    {
        foreach (Capability::presets()['catalog'] as $capability) {
            if ('customers' === $capability->group() || 'orders' === $capability->group()) {
                self::assertFalse($capability->isWrite(), $capability->value);
            }
            self::assertNotSame(Capability::PERSONAL_DATA_READ, $capability);
            self::assertNotSame(Capability::ADDRESSES_READ, $capability);
        }
    }

    public function testPresets_FullPreset_ContainsEveryCapability(): void
    {
        self::assertCount(count(Capability::cases()), Capability::presets()['full']);
    }

    public function testAddresses_MapToTheAddressesPage(): void
    {
        self::assertSame('ROLE_MOD_TAB_ADMINADDRESSES_UPDATE', Capability::ADDRESSES_UPDATE->psRole());
        self::assertSame('ROLE_MOD_TAB_ADMINORDERS_DELETE', Capability::ORDERS_DELETE->psRole());
        self::assertSame('ROLE_MOD_TAB_ADMINCATEGORIES_CREATE', Capability::CATEGORIES_CREATE->psRole());
    }

    public function testDenialHint_ProfileReason_NamesThePageAndPermission(): void
    {
        $hint = DenialReason::NOT_ALLOWED_BY_EMPLOYEE_PROFILE->hint(Capability::CUSTOMERS_DELETE);

        self::assertStringContainsString('AdminCustomers', $hint);
        self::assertStringContainsString('delete', $hint);
    }
}
