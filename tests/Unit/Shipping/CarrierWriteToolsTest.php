<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Shipping;

use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Order\CarrierLister;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Shipping\CarrierEditor;
use Mintfull\MintyMcpServer\Shipping\ShippingPreferences;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tests\Unit\Order\OrderTestCase;
use Mintfull\MintyMcpServer\Tool\CarrierTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class CarrierWriteToolsTest extends OrderTestCase
{
    private CarrierEditor&MockObject $editor;
    private ShippingPreferences&MockObject $preferences;
    private LanguageResolver&MockObject $languages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->editor = $this->createMock(CarrierEditor::class);
        $this->preferences = $this->createMock(ShippingPreferences::class);
        $this->languages = $this->createMock(LanguageResolver::class);
        $this->languages->method('languages')->willReturn([['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français'], ['id_lang' => 2, 'iso_code' => 'en', 'name' => 'English']]);
        $this->languages->method('toLangValues')->willReturn([1 => 'Demain', 2 => 'Tomorrow']);
    }

    private function tools(): CarrierTools
    {
        return new CarrierTools($this->createMock(CarrierLister::class), $this->languages, $this->editor, $this->preferences);
    }

    /**
     * @return iterable<string, array{string, Capability, bool, bool}>
     */
    public static function provideRights(): iterable
    {
        yield 'carrier_get' => ['carrier_get', Capability::CARRIERS_READ, true, false];
        yield 'carrier_update' => ['carrier_update', Capability::CARRIERS_UPDATE, false, true];
        yield 'carrier_set_ranges' => ['carrier_set_ranges', Capability::CARRIERS_UPDATE, false, true];
        yield 'carrier_set_active' => ['carrier_set_active', Capability::CARRIERS_UPDATE, false, true];
        yield 'shipping_preferences_get' => ['shipping_preferences_get', Capability::CARRIERS_READ, true, false];
        yield 'shipping_preferences_update' => ['shipping_preferences_update', Capability::SHIPPING_UPDATE, false, true];
    }

    #[DataProvider('provideRights')]
    public function testRights_EachTool_HasItsRightAndIsRecordedWhenItWrites(string $name, Capability $right, bool $readOnly, bool $recorded): void
    {
        $tool = self::tool($this->tools(), $name);

        self::assertSame([$right, $readOnly, $recorded], [$tool->capability, $tool->readOnly, UndoPolicy::records($tool)]);
    }

    public function testRights_NewCapabilities_AreBackOfficeTabsOfTheOrdersGroup(): void
    {
        self::assertSame(['AdminCarriers', 'update', 'orders'], [Capability::CARRIERS_UPDATE->tabClassName(), Capability::CARRIERS_UPDATE->permission(), Capability::CARRIERS_UPDATE->group()]);
        self::assertSame(['AdminShipping', 'update', 'orders'], [Capability::SHIPPING_UPDATE->tabClassName(), Capability::SHIPPING_UPDATE->permission(), Capability::SHIPPING_UPDATE->group()]);
        self::assertNotContains(Capability::CARRIERS_UPDATE, Capability::defaults());
        self::assertSnakeCaseArguments($this->tools()->getTools());
    }

    public function testCarrierUpdate_Arguments_AreMappedToCarrierSettings(): void
    {
        $this->editor->expects(self::once())->method('update')->with(
            self::anything(),
            2,
            [
                'name' => 'Express',
                'delay' => [1 => 'Demain', 2 => 'Tomorrow'],
                'url' => 'https://track.example.test/@',
                'shipping_handling' => false,
                'max_weight' => 30.0,
                'zones' => [1, 9],
            ],
            true,
            false
        )->willReturn([]);

        (self::tool($this->tools(), 'carrier_update')->handler)(new Args([
            'id_carrier' => 2,
            'name' => 'Express',
            'delay' => 'Demain',
            'tracking_url' => 'https://track.example.test/@',
            'handling_fees' => false,
            'max_weight' => 30,
            'zones' => [1, 9],
            'all_shops' => true,
        ]), self::context());
    }

    public function testCarrierSetRanges_DryRun_IsTheDefault(): void
    {
        $ranges = [['from' => 0, 'to' => 2, 'price' => 5]];
        $this->editor->expects(self::once())->method('setRanges')->with(self::anything(), 2, 'price', $ranges, null, false, true)->willReturn([]);

        (self::tool($this->tools(), 'carrier_set_ranges')->handler)(new Args(['id_carrier' => 2, 'billing' => 'price', 'ranges' => $ranges]), self::context());
    }

    public function testShippingPreferencesUpdate_OnlyKnownSettings_ArePassed(): void
    {
        $this->preferences->expects(self::once())->method('update')->with(1, ['free_shipping_from_amount' => 50], true)->willReturn([]);

        (self::tool($this->tools(), 'shipping_preferences_update')->handler)(new Args(['free_shipping_from_amount' => 50, 'dry_run' => true]), self::context());
    }
}
