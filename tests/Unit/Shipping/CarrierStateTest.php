<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Shipping;

use Mintfull\MintyMcpServer\Shipping\CarrierState;
use Mintfull\MintyMcpServer\Shipping\CarrierVersioning;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CarrierStateTest extends TestCase
{
    public function testChangedKeys_StoredAsJson_ComparesEqual(): void
    {
        $state = CarrierState::normalize([
            'name' => 'My carrier',
            'delay' => [1 => 'Demain', 2 => 'Tomorrow'],
            'zones' => [9, 1],
            'ranges' => [['from' => 0, 'to' => 2, 'prices' => [1 => 5, 9 => 7.5]]],
        ]);
        // The history stores the state as JSON: int keys become strings, floats may become ints.
        $decoded = json_decode((string) json_encode($state), true);

        self::assertSame([], CarrierState::changedKeys($state, $decoded));
        self::assertSame([1, 9], $state['zones']);
    }

    public function testWith_DelayForOneLanguage_KeepsTheOthers(): void
    {
        $current = CarrierState::normalize(['delay' => [1 => 'Demain', 2 => 'Tomorrow']]);

        $target = CarrierState::with($current, ['delay' => [2 => 'Next day']]);

        self::assertSame([1 => 'Demain', 2 => 'Next day'], $target['delay']);
        self::assertSame(['delay'], CarrierState::changedKeys($current, $target));
    }

    public function testWith_UnknownSetting_Throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        CarrierState::with(CarrierState::normalize([]), ['id_reference' => 3]);
    }

    public function testDisplay_Ranges_OneLinePerRange(): void
    {
        $text = CarrierState::display('ranges', [
            ['from' => 2, 'to' => 10, 'prices' => [1 => 7.5]],
            ['from' => 0, 'to' => 2, 'prices' => [1 => 5, 9 => 0]],
        ]);

        self::assertSame('0-2: zone 1 = 5, zone 9 = 0 | 2-10: zone 1 = 7.5', $text);
        self::assertSame('1', CarrierState::display('active', true));
        self::assertSame('lang 1: Demain', CarrierState::display('delay', [1 => 'Demain']));
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function provideRules(): iterable
    {
        yield 'PrestaShop 8.1' => ['8.1.7', false, CarrierVersioning::RULE_ALWAYS];
        yield 'PrestaShop 8.2, flag on' => ['8.2.1', true, CarrierVersioning::RULE_ALWAYS];
        yield 'PrestaShop 9.0, migrated page' => ['9.0.0', true, CarrierVersioning::RULE_WHEN_USED];
        yield 'PrestaShop 9.2, migrated page' => ['9.2.0', true, CarrierVersioning::RULE_WHEN_USED];
        yield 'PrestaShop 9.2, legacy page' => ['9.2.0', false, CarrierVersioning::RULE_ALWAYS];
    }

    #[DataProvider('provideRules')]
    public function testRule_ByVersion_MatchesTheBackOffice(string $version, bool $migrated, string $expected): void
    {
        self::assertSame($expected, CarrierVersioning::rule($version, $migrated));
    }

    /**
     * @return iterable<string, array{string, list<string>, int, bool}>
     */
    public static function provideCopies(): iterable
    {
        yield 'every edit, no order' => [CarrierVersioning::RULE_ALWAYS, ['name'], 0, true];
        yield 'when used, no order' => [CarrierVersioning::RULE_WHEN_USED, ['ranges'], 0, false];
        yield 'when used, orders' => [CarrierVersioning::RULE_WHEN_USED, ['ranges'], 3, true];
        yield 'list toggle active' => [CarrierVersioning::RULE_ALWAYS, ['active'], 5, false];
        yield 'list toggle is_free' => [CarrierVersioning::RULE_ALWAYS, ['is_free'], 5, false];
        yield 'is_free and handling' => [CarrierVersioning::RULE_ALWAYS, ['is_free', 'shipping_handling'], 0, true];
        yield 'nothing changed' => [CarrierVersioning::RULE_ALWAYS, [], 5, false];
    }

    /**
     * @param list<string> $changed
     */
    #[DataProvider('provideCopies')]
    public function testCopies_ByRuleAndOrders_CopiesOnlyWhenTheCoreDoes(string $rule, array $changed, int $orders, bool $expected): void
    {
        self::assertSame($expected, CarrierVersioning::copies($rule, $changed, $orders));
    }
}
