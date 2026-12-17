<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleParser;
use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleRepository;
use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleService;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\TaxRateResolver;
use Mintfull\MintyMcpServer\Tool\PriceRuleTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class PriceRuleToolsTest extends CatalogStructureTestCase
{
    private PriceRuleRepository&MockObject $rules;
    private PriceRuleService&MockObject $service;
    private PriceRuleTools $tools;
    /** @var array{min: float, max: float, tax_rules_groups: list<int>}|null prices of the products the rule picks */
    private ?array $priceRange = ['min' => 10.0, 'max' => 200.0, 'tax_rules_groups' => [1]];
    /** @var (\Closure(list<list<array{type: string, id: int}>>): ?array)|null prices by the conditions given, when set */
    private ?\Closure $priceRangeOf = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = $this->createMock(PriceRuleRepository::class);
        $this->rules->method('conditionTargetExists')->willReturn(true);
        // The products picked are those at the lowest and at the highest price of the range, without combination.
        $range = fn (array $groups): ?array => null === $this->priceRangeOf ? $this->priceRange : ($this->priceRangeOf)($groups);
        $this->rules->method('taxRulesGroups')->willReturnCallback(static fn (array $groups): array => $range($groups)['tax_rules_groups'] ?? []);
        $this->rules->method('highestDiscount')->willReturnCallback(static function (array $groups, int $idShop, ?float $fixed, float $amount, float $percent) use ($range): ?float {
            $prices = $range($groups);
            if (null === $prices) {
                return null;
            }
            $off = static fn (float $price): float => (1 - max(0.0, ($fixed ?? $price) * (1 - $percent / 100) - $amount) / $price) * 100;

            return max(0.0, $off($prices['min']), $off($prices['max']));
        });
        // 1 EUR (default) = 1.10 USD.
        $this->rules->method('conversionRate')->willReturnCallback(static fn (int $id): ?float => [0 => 1.0, 1 => 1.0, 2 => 1.1][$id] ?? null);
        $this->rules->method('currencyId')->willReturnCallback(static fn (string $iso): ?int => ['EUR' => 1, 'USD' => 2, 'GBP' => 3][$iso] ?? null);
        $this->rules->method('rule')->willReturnCallback(static fn (int $id): ?array => match ($id) {
            5 => self::rule(5, 1),
            6 => self::rule(6, 0),
            7 => self::rule(7, 2),
            // A fixed price of 15 validated on a cheap category.
            8 => ['price' => 15.0, 'reduction' => 0.0] + self::rule(8, 1),
            default => null,
        });
        $this->service = $this->createMock(PriceRuleService::class);
        $taxRates = $this->createStub(TaxRateResolver::class);
        $taxRates->method('rateForGroup')->willReturnCallback(static fn (int $group): float => [1 => 20.0, 2 => 5.5][$group] ?? 0.0);
        $this->tools = new PriceRuleTools(
            $this->rules,
            new PriceRuleParser($this->rules),
            $this->service,
            $this->scope(),
            $this->languages(),
            $this->createStub(ModuleLogger::class),
            $this->priceGuard(),
            $taxRates
        );
    }

    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $this->assertToolContracts($this->tools, [
            'price_rules_list' => [Capability::PRICE_RULES_READ, true, false, true],
            'price_rule_get' => [Capability::PRICE_RULES_READ, true, false, true],
            'price_rule_create' => [Capability::PRICE_RULES_CREATE, false, false, false],
            'price_rule_update' => [Capability::PRICE_RULES_UPDATE, false, false, true],
            'price_rule_delete' => [Capability::PRICE_RULES_DELETE, false, true, false],
        ]);
    }

    public function testGetRule_RuleOfAnotherShop_IsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No catalog price rule #7 on this shop.');

        $this->call($this->tools, 'price_rule_get', ['price_rule_id' => 7]);
    }

    public function testGetRule_NamesTheConditions(): void
    {
        $this->rules->method('conditions')->willReturn([5 => [[['type' => 'category', 'id' => 4]]]]);
        $this->rules->method('conditionName')->with('category', 4, 1)->willReturn('Chaussures');
        $this->rules->method('productsApplied')->willReturn(12);

        $result = $this->call($this->tools, 'price_rule_get', ['price_rule_id' => 5]);

        self::assertSame([[['type' => 'category', 'id' => 4, 'name' => 'Chaussures']]], $result['price_rule']['conditions']);
        self::assertSame(12, $result['products_with_its_price']);
    }

    public function testCreateRule_DefaultsToDryRun_WithTheProductEstimate(): void
    {
        $this->rules->method('productsMatching')->willReturn(42);
        $this->service->expects(self::never())->method('create');

        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction' => 10, 'reduction_type' => 'percentage']);

        self::assertTrue($result['dry_run']);
        self::assertSame(42, $result['products_matching_estimate']);
        self::assertSame(1, $result['rule']['id_shop']);
    }

    public function testCreateRule_Confirmed_CreatesIt(): void
    {
        $this->service->expects(self::once())->method('create')->willReturn(9);
        $this->rules->method('productsApplied')->willReturn(3);

        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction' => 5, 'dry_run' => false]);

        self::assertTrue($result['created']);
        self::assertSame(9, $result['id_specific_price_rule']);
    }

    public function testUpdateRule_RuleOfAllShopsWithoutAllShops_IsRefused(): void
    {
        $this->service->expects(self::never())->method('update');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('applies on every shop');

        $this->call($this->tools, 'price_rule_update', ['price_rule_id' => 6, 'reduction' => 15, 'dry_run' => false]);
    }

    public function testUpdateRule_RuleOfAllShopsWithoutAuthorityOnEachShop_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->service->expects(self::never())->method('update');

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'price_rule_update', ['price_rule_id' => 6, 'reduction' => 15, 'dry_run' => false, 'all_shops' => true]);
    }

    public function testUpdateRule_ConditionsGiven_ReplacesThem(): void
    {
        $this->rules->method('conditions')->willReturn([]);
        $this->service->expects(self::once())->method('update')->with(5, self::anything(), true);

        $result = $this->call($this->tools, 'price_rule_update', [
            'price_rule_id' => 5,
            'conditions' => [[['type' => 'manufacturer', 'id' => 2]]],
            'dry_run' => false,
        ]);

        self::assertTrue($result['updated']);
        self::assertSame([[['type' => 'manufacturer', 'id' => 2]]], $result['rule']['conditions']);
    }

    public function testDeleteRule_DefaultsToDryRun_AndKeepsTheRule(): void
    {
        $this->rules->method('conditions')->willReturn([5 => [[['type' => 'category', 'id' => 4]]]]);
        $this->rules->method('productsApplied')->willReturn(8);
        $this->service->expects(self::never())->method('delete');

        $result = $this->call($this->tools, 'price_rule_delete', ['price_rule_id' => 5]);

        self::assertTrue($result['dry_run']);
        self::assertSame(8, $result['products_losing_its_price']);
        self::assertSame('Rule 5', $result['price_rule']['name']);
        self::assertSame([[['type' => 'category', 'id' => 4]]], $result['price_rule']['conditions']);
    }

    public function testDeleteRule_Confirmed_Deletes(): void
    {
        $this->service->expects(self::once())->method('delete')->with(5);

        $result = $this->call($this->tools, 'price_rule_delete', ['price_rule_id' => 5, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function rule(int $id, int $idShop): array
    {
        return [
            'id_specific_price_rule' => $id, 'name' => 'Rule ' . $id, 'id_shop' => $idShop, 'currency' => null, 'country' => null, 'id_group' => 0,
            'from_quantity' => 1, 'price' => -1.0, 'reduction_type' => 'amount', 'reduction' => 5.0, 'reduction_tax' => true,
            'date_from' => null, 'date_to' => null,
        ];
    }

    public function testCreateRule_LargeSelection_WarnsThatTheApplyCanStopHalfWay(): void
    {
        $this->rules->method('productsMatching')->willReturn(PriceRuleTools::LARGE_APPLY + 1);

        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction' => 10, 'conditions' => [[['type' => 'category', 'id' => 4]]]]);

        self::assertTrue($result['dry_run']);
        self::assertStringContainsString('partly applied', $result['warnings'][0]);
    }

    public function testCreateRule_EveryProduct_WritesOneRowAndDoesNotWarn(): void
    {
        $this->rules->method('productsMatching')->willReturn(PriceRuleTools::LARGE_APPLY * 10);

        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction' => 10]);

        self::assertArrayNotHasKey('warnings', $result);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, bool}>
     */
    public static function ruleLimitProvider(): iterable
    {
        yield 'percentage below the limit' => [['reduction_type' => 'percentage', 'reduction' => 30], 50, false];
        yield 'percentage at the limit' => [['reduction_type' => 'percentage', 'reduction' => 50], 50, false];
        yield 'percentage above the limit' => [['reduction_type' => 'percentage', 'reduction' => 70], 50, true];
        yield 'percentage above, limit 0' => [['reduction_type' => 'percentage', 'reduction' => 70], 0, false];
        // The products picked cost from 10 to 200 tax excluded.
        yield 'amount below the lowest price limit' => [['reduction_type' => 'amount', 'reduction' => 5, 'reduction_tax' => false], 50, false];
        yield 'amount above half the lowest price' => [['reduction_type' => 'amount', 'reduction' => 6, 'reduction_tax' => false], 50, true];
        // Tax included: 6 / 1.20 = 5 tax excluded, at the limit.
        yield 'amount tax included, brought to tax excluded' => [['reduction_type' => 'amount', 'reduction' => 6, 'reduction_tax' => true], 50, false];
        yield 'amount reaching the lowest price' => [['reduction_type' => 'amount', 'reduction' => 500], 50, true];
        yield 'amount in USD, converted' => [['reduction_type' => 'amount', 'reduction' => 5.5, 'currency' => 'USD'], 50, false];
        yield 'fixed price of 0' => [['price' => 0, 'reduction' => 0], 50, true];
        yield 'fixed price of 0, limit 0' => [['price' => 0, 'reduction' => 0], 0, false];
        yield 'fixed price against the highest price, below' => [['price' => 150, 'reduction' => 0], 50, false];
        yield 'fixed price against the highest price, above' => [['price' => 90, 'reduction' => 0], 50, true];
        yield 'percentage with a fixed price is measured' => [['reduction_type' => 'percentage', 'reduction' => 95, 'price' => 1000], 50, true];
        yield 'percentage with a fixed price, combined' => [['reduction_type' => 'percentage', 'reduction' => 40, 'price' => 150], 50, true];
        yield 'small percentage with a high fixed price' => [['reduction_type' => 'percentage', 'reduction' => 10, 'price' => 1000], 50, false];
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function taxIncludedAmountProvider(): iterable
    {
        // Cheapest product 18 tax excluded at 20 %: 10 tax included = 8.33 tax excluded = 46 %.
        yield 'amount tax included: 46 %, accepted' => [true, false];
        // 10 tax excluded = 56 %.
        yield 'amount tax excluded: 56 %, refused' => [false, true];
    }

    #[DataProvider('taxIncludedAmountProvider')]
    public function testCreateRule_AmountTaxIncluded_IsComparedTaxExcludedWithTheLowestRate(bool $taxIncluded, bool $over): void
    {
        $this->priceRange = ['min' => 18.0, 'max' => 40.0, 'tax_rules_groups' => [1]];

        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction_type' => 'amount', 'reduction' => 10, 'reduction_tax' => $taxIncluded]);

        self::assertSame($over, isset($result['over_limit']));
    }

    public function testCreateRule_AmountTaxIncluded_UsesTheLowestTaxRateOfTheProductsPicked(): void
    {
        // 5.5 % is the lowest rate: 10 / 1.055 = 9.48 tax excluded = 52.7 % of 18.
        $this->priceRange = ['min' => 18.0, 'max' => 40.0, 'tax_rules_groups' => [1, 2]];

        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction_type' => 'amount', 'reduction' => 10, 'reduction_tax' => true]);

        self::assertEqualsWithDelta(52.66, $result['over_limit'][0]['value_percent'], 0.01);
    }

    public function testUpdateRule_ConditionsWidenedOnAFixedPriceRule_IsMeasuredAgainAndRefused(): void
    {
        // Rule 8 sets 15 on category 4 (products up to 20: 25 %); without conditions it reaches products at 200 (92.5 %).
        $this->rules->method('conditions')->willReturn([8 => [[['type' => 'category', 'id' => 4]]]]);
        $this->priceRangeOf = static fn (array $groups): array => [] === $groups
            ? ['min' => 10.0, 'max' => 200.0, 'tax_rules_groups' => [1]]
            : ['min' => 12.0, 'max' => 20.0, 'tax_rules_groups' => [1]];
        $this->service->expects(self::never())->method('update');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The discount of 92.5 % on catalog price rule #8 is above the limit of 50 %');

        $this->call($this->tools, 'price_rule_update', ['price_rule_id' => 8, 'conditions' => [], 'dry_run' => false]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function remeasuredArgumentProvider(): iterable
    {
        yield 'conditions' => [['conditions' => []]];
        yield 'currency' => [['currency' => 'USD']];
        yield 'reduction_tax' => [['reduction_tax' => false]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('remeasuredArgumentProvider')]
    public function testUpdateRule_ArgumentTheMeasureDependsOn_MeasuresTheMergedRuleAgain(array $arguments): void
    {
        $this->rules->method('conditions')->willReturn([]);
        // Rule 8 (fixed price 15) against products up to 200: 92.5 %.
        $result = $this->call($this->tools, 'price_rule_update', ['price_rule_id' => 8] + $arguments);

        self::assertTrue($result['would_be_refused']);
    }

    public function testCreateRule_FixedPriceOfZero_IsAHundredPercentDiscount(): void
    {
        $this->service->expects(self::never())->method('create');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The discount of 100 % on the new catalog price rule is above the limit of 50 %');

        $this->call($this->tools, 'price_rule_create', ['name' => 'Free', 'price' => 0, 'reduction' => 0, 'dry_run' => false]);
    }

    public function testCreateRule_AmountWithoutPricedProduct_NeedsConfirmation(): void
    {
        $this->priceRange = null;

        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction_type' => 'amount', 'reduction' => 5]);

        self::assertNull($result['over_limit'][0]['value_percent']);
        self::assertStringContainsString('no product the rule picks', $result['over_limit'][0]['not_measured']);
        self::assertTrue($result['would_be_refused']);
    }

    public function testCreateRule_AmountInACurrencyWithoutRate_NeedsConfirmation(): void
    {
        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction_type' => 'amount', 'reduction' => 1, 'currency' => 'GBP']);

        self::assertStringContainsString('no conversion rate', $result['over_limit'][0]['not_measured']);
    }

    /**
     * @param array<string, mixed> $terms
     */
    #[DataProvider('ruleLimitProvider')]
    public function testCreateRule_DryRun_ReportsAReductionAboveTheLimit(array $terms, int $limit, bool $over): void
    {
        \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = $limit;
        $this->service->expects(self::never())->method('create');

        $result = $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes'] + $terms);

        self::assertSame($over, isset($result['over_limit']));
        self::assertSame($over, $result['would_be_refused'] ?? false);
    }

    public function testCreateRule_AboveTheLimitWithoutConfirmation_IsRefused(): void
    {
        $this->service->expects(self::never())->method('create');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The discount of 70 % on the new catalog price rule is above the limit of 50 %');

        $this->call($this->tools, 'price_rule_create', ['name' => 'Soldes', 'reduction_type' => 'percentage', 'reduction' => 70, 'dry_run' => false]);
    }

    public function testCreateRule_AboveTheLimitConfirmed_CreatesItAndAudits(): void
    {
        $this->auditLog->expects(self::once())->method('add')->willReturn(5);
        $this->service->expects(self::once())->method('create')->willReturn(9);

        $result = $this->call($this->tools, 'price_rule_create', [
            'name' => 'Soldes', 'reduction_type' => 'percentage', 'reduction' => 70, 'dry_run' => false, 'confirm_over_limit' => true,
        ]);

        self::assertTrue($result['created']);
    }

    public function testUpdateRule_NewPercentageAboveTheLimit_IsRefused(): void
    {
        $this->rules->method('conditions')->willReturn([]);
        $this->service->expects(self::never())->method('update');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('catalog price rule #5 is above the limit');

        $this->call($this->tools, 'price_rule_update', ['price_rule_id' => 5, 'reduction_type' => 'percentage', 'reduction' => 80, 'dry_run' => false]);
    }

    public function testUpdateRule_DatesOnly_IsNotMeasuredAgain(): void
    {
        \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = 1;
        $this->rules->method('conditions')->willReturn([]);
        $this->service->expects(self::once())->method('update');

        $result = $this->call($this->tools, 'price_rule_update', ['price_rule_id' => 5, 'date_to' => '2026-12-31', 'dry_run' => false]);

        self::assertTrue($result['updated']);
    }
}
