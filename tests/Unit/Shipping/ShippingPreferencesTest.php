<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Shipping;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Shipping\CarrierReader;
use Mintfull\MintyMcpServer\Shipping\ShippingPreferences;
use Mintfull\MintyMcpServer\Shipping\ShippingSettingsStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ShippingPreferencesTest extends TestCase
{
    private ShippingSettingsStore&MockObject $store;
    private CarrierReader&MockObject $carriers;

    /** @var array<string, string> */
    private array $values = [
        'PS_SHIPPING_FREE_PRICE' => '0',
        'PS_SHIPPING_FREE_WEIGHT' => '0',
        'PS_SHIPPING_HANDLING' => '2',
        'PS_CARRIER_DEFAULT' => '1',
        'PS_CARRIER_DEFAULT_SORT' => '1',
        'PS_CARRIER_DEFAULT_ORDER' => '0',
    ];

    protected function setUp(): void
    {
        $this->store = $this->createMock(ShippingSettingsStore::class);
        $this->store->method('get')->willReturnCallback(fn (string $key): string => $this->values[$key] ?? '');
        $this->store->method('level')->willReturn(ShippingSettingsStore::LEVEL_GLOBAL);
        $this->carriers = $this->createMock(CarrierReader::class);
        $this->carriers->method('row')->willReturnCallback(static fn (int $id): ?array => match ($id) {
            2 => ['id_carrier' => 2, 'id_reference' => 2, 'name' => 'My carrier', 'deleted' => '0', 'active' => '1'],
            3 => ['id_carrier' => 3, 'id_reference' => 3, 'name' => 'My cheap carrier', 'deleted' => '0', 'active' => '0'],
            5 => ['id_carrier' => 5, 'id_reference' => 2, 'name' => 'My carrier', 'deleted' => '1', 'active' => '1'],
            6 => ['id_carrier' => 6, 'id_reference' => 6, 'name' => 'Other shop', 'deleted' => '0', 'active' => '1'],
            default => null,
        });
        $this->carriers->method('liveVersion')->willReturn(2);
        $this->carriers->method('shops')->willReturnCallback(static fn (int $id): array => 6 === $id ? [2] : [1]);
    }

    private function preferences(): ShippingPreferences
    {
        return new ShippingPreferences($this->store, $this->carriers);
    }

    public function testGet_CurrentValues_AsTheToolShowsThem(): void
    {
        $result = $this->preferences()->get(1);

        self::assertSame([
            'free_shipping_from_amount' => 0.0,
            'free_shipping_from_weight' => 0.0,
            'handling_charge' => 2.0,
            'default_carrier' => 1,
            'carrier_sort' => 'position',
            'carrier_sort_order' => 'asc',
        ], $result['settings']);
    }

    public function testUpdate_FreeShippingFromAmount_WritesTheKeyOnly(): void
    {
        $this->store->expects(self::once())->method('set')->with('PS_SHIPPING_FREE_PRICE', '49.9', 1);

        $result = $this->preferences()->update(1, ['free_shipping_from_amount' => 49.9, 'handling_charge' => '2'], false);

        self::assertSame(['free_shipping_from_amount'], $result['changed']);
        self::assertSame(['free_shipping_from_amount' => 0.0], $result['before']);
        self::assertSame(['free_shipping_from_amount' => 49.9], $result['after']);
    }

    public function testUpdate_SameValue_WritesNothingAndAnswersEmptyObjects(): void
    {
        $this->store->expects(self::never())->method('set');

        $result = $this->preferences()->update(1, ['handling_charge' => 2], false);

        self::assertSame([], $result['changed']);
        self::assertSame('{"before":{},"after":{}}', json_encode(['before' => $result['before'], 'after' => $result['after']]));
    }

    public function testUpdate_DryRun_WritesNothing(): void
    {
        $this->store->expects(self::never())->method('set');

        $result = $this->preferences()->update(1, ['free_shipping_from_weight' => 10, 'carrier_sort' => 'price'], true);

        self::assertTrue($result['dry_run']);
        self::assertSame(['free_shipping_from_weight', 'carrier_sort'], $result['changed']);
    }

    public function testUpdate_DefaultCarrierChoices_AreStoredAsTheCoreValues(): void
    {
        $this->store->expects(self::exactly(2))->method('set')->willReturnCallback(static function (string $key, string $value): void {
            self::assertSame(['PS_CARRIER_DEFAULT', '-2'] === [$key, $value] || ['PS_CARRIER_DEFAULT_ORDER', '1'] === [$key, $value], true);
        });

        $this->preferences()->update(1, ['default_carrier' => 'best_grade', 'carrier_sort_order' => 'desc'], false);
    }

    public function testUpdate_DefaultCarrierEnabledOnTheShop_IsAccepted(): void
    {
        $this->store->expects(self::once())->method('set')->with('PS_CARRIER_DEFAULT', '2', 1);

        $result = $this->preferences()->update(1, ['default_carrier' => 2], false);

        self::assertSame(['default_carrier' => 2], $result['after']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidUpdates(): iterable
    {
        yield 'nothing' => [[], 'Nothing to change'];
        yield 'negative amount' => [['free_shipping_from_amount' => -1], 'from 0'];
        yield 'text amount' => [['handling_charge' => 'free'], 'must be a number'];
        yield 'unknown sort' => [['carrier_sort' => 'name'], 'one of: price, position'];
        yield 'default carrier disabled' => [['default_carrier' => 3], 'is disabled'];
        yield 'default carrier old version' => [['default_carrier' => 5], 'old version'];
        yield 'default carrier of another shop' => [['default_carrier' => 6], 'not offered on this shop'];
        yield 'default carrier text' => [['default_carrier' => 'cheapest'], 'best_price'];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('provideInvalidUpdates')]
    public function testUpdate_InvalidValue_IsRefused(array $changes, string $message): void
    {
        $this->store->expects(self::never())->method('set');
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->preferences()->update(1, $changes, false);
    }
}
