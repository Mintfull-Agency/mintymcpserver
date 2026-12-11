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
use Mintfull\MintyMcpServer\Tool\PriceRuleTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class PriceRuleToolsTest extends CatalogStructureTestCase
{
    private PriceRuleRepository&MockObject $rules;
    private PriceRuleService&MockObject $service;
    private PriceRuleTools $tools;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = $this->createMock(PriceRuleRepository::class);
        $this->rules->method('conditionTargetExists')->willReturn(true);
        $this->rules->method('rule')->willReturnCallback(static fn (int $id): ?array => match ($id) {
            5 => self::rule(5, 1),
            6 => self::rule(6, 0),
            7 => self::rule(7, 2),
            default => null,
        });
        $this->service = $this->createMock(PriceRuleService::class);
        $this->tools = new PriceRuleTools(
            $this->rules,
            new PriceRuleParser($this->rules),
            $this->service,
            $this->scope(),
            $this->languages(),
            $this->createStub(ModuleLogger::class),
            $this->priceGuard()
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
        yield 'amount: no price to compare with' => [['reduction_type' => 'amount', 'reduction' => 500], 50, false];
        yield 'percentage on a fixed price: not measured' => [['reduction_type' => 'percentage', 'reduction' => 70, 'price' => 10], 50, false];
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
