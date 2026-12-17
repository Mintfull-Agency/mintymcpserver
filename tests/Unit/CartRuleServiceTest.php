<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\CartRuleChanges;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Pricing\PriceReader;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\CartRuleRepository;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\CartRuleService;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CartRuleServiceTest extends TestCase
{
    private const DATES = ['date_from' => '2026-12-01 00:00:00', 'date_to' => '2026-12-31 23:59:59'];

    /** @var array<string, mixed> */
    private array $configuration = [];
    private int $averageReads = 0;

    protected function setUp(): void
    {
        $this->configuration = \Configuration::$values;
    }

    protected function tearDown(): void
    {
        \Shop::$multistore = false;
        \CartRule::$deleted = [];
        \Configuration::$values = $this->configuration;
    }

    /**
     * @return iterable<string, array{array<string, scalar>, string}>
     */
    public static function invalidRuleProvider(): iterable
    {
        yield 'percent and amount' => [['reduction_percent' => 10.0, 'reduction_amount' => 5.0], 'not both'];
        yield 'no action' => [[], 'needs an action'];
        yield 'cheapest product with amount' => [['reduction_amount' => 5.0, 'reduction_product' => -1], 'cheapest product'];
        yield 'product selection' => [['reduction_percent' => 10.0, 'reduction_product' => -2], 'selection of products'];
        yield 'unknown gift product' => [['gift_product' => 999], 'gift_product'];
        yield 'customer of another shop' => [['free_shipping' => true, 'id_customer' => 77], 'Customer #77'];
        yield 'end before start' => [['free_shipping' => true, 'date_from' => '2026-12-01 00:00:00', 'date_to' => '2026-11-01 00:00:00'], 'date_to'];
        yield 'code already used' => [['free_shipping' => true, 'code' => 'TAKEN'], 'already used'];
    }

    /**
     * @param array<string, scalar> $fields
     */
    #[DataProvider('invalidRuleProvider')]
    public function testCreate_InvalidRule_IsRejected(array $fields, string $message): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage($message);

        $this->service()->create(new CartRuleChanges($fields, [1 => 'Promo'], false), 1, 1);
    }

    public function testCreate_ValidPercentRule_ReturnsPresentedRule(): void
    {
        $result = $this->service()->create(
            new CartRuleChanges(['reduction_percent' => 20.0, 'code' => ' BF2026 '], [1 => 'Black Friday'], false),
            1,
            1
        );

        self::assertSame('BF2026', $result['code']);
        self::assertSame(20.0, $result['actions']['reduction_percent']);
    }

    public function testCreate_MultistoreLinkFails_RollsBackTheRule(): void
    {
        \Shop::$multistore = true;

        try {
            $this->service(restrictToShopSucceeds: false)->create(
                new CartRuleChanges(['free_shipping' => true], [1 => 'Free shipping'], false),
                1,
                1
            );
            self::fail('A ToolException was expected.');
        } catch (ToolException $e) {
            self::assertStringContainsString('nothing was created', $e->getMessage());
        }

        self::assertCount(1, \CartRule::$deleted);
    }

    /**
     * @return iterable<string, array{0: array<string, scalar>, 1: int, 2: bool, 3?: float|null}>
     */
    public static function discountLimitProvider(): iterable
    {
        yield 'percent below the limit' => [['reduction_percent' => 40.0], 50, false];
        yield 'percent at the limit' => [['reduction_percent' => 50.0], 50, false];
        yield 'percent above the limit' => [['reduction_percent' => 60.0], 50, true];
        yield 'percent above, limit 0' => [['reduction_percent' => 90.0], 0, false];
        yield 'amount below the order minimum limit' => [['reduction_amount' => 20.0, 'minimum_amount' => 50.0], 50, false];
        yield 'amount above the order minimum limit' => [['reduction_amount' => 30.0, 'minimum_amount' => 50.0], 50, true];
        // Without a comparable minimum: against the average order of the shop (80 by default).
        yield 'amount without a minimum, below the average order limit' => [['reduction_amount' => 30.0], 50, false];
        yield 'amount without a minimum, above the average order limit' => [['reduction_amount' => 300.0], 50, true];
        yield 'amount without a minimum and no order: confirmation needed' => [['reduction_amount' => 1.0], 50, true, null];
        yield 'amount without a minimum and no order, limit 0' => [['reduction_amount' => 300.0], 0, false, null];
        yield 'amount and minimum on other tax bases: against the average' => [['reduction_amount' => 30.0, 'minimum_amount' => 50.0, 'minimum_amount_tax' => true], 50, false];
        // 1 EUR (default) = 1.10 USD (currency 2); currency 3 has no rate.
        yield 'amount in USD, below the average once converted' => [['reduction_amount' => 30.0, 'minimum_amount' => 50.0, 'reduction_currency' => 2], 50, false];
        yield 'amount in USD, above the average once converted' => [['reduction_amount' => 50.0, 'minimum_amount' => 50.0, 'reduction_currency' => 2], 50, true];
        yield 'amount in a currency without a rate' => [['reduction_amount' => 1.0, 'reduction_currency' => 3], 50, true];
        // Product 5 costs 40 before any reduction (44 USD).
        yield 'amount on a product, below' => [['reduction_amount' => 10.0, 'reduction_product' => 5], 50, false];
        yield 'amount on a product, above' => [['reduction_amount' => 30.0, 'reduction_product' => 5], 50, true];
        yield 'amount on a product, above on its cheapest combination' => [['reduction_amount' => 10.0, 'reduction_product' => 6], 50, true];
        yield 'amount in USD on a product, below' => [['reduction_amount' => 20.0, 'reduction_product' => 5, 'reduction_currency' => 2], 50, false];
        yield 'amount in USD on a product, above' => [['reduction_amount' => 30.0, 'reduction_product' => 5, 'reduction_currency' => 2], 50, true];
        yield 'gift product: 100 % of it' => [['gift_product' => 5], 50, true];
        yield 'gift product, limit 0' => [['gift_product' => 5], 0, false];
        yield 'gift product without a price' => [['gift_product' => 7], 50, false];
    }

    /**
     * @param array<string, scalar> $fields
     */
    #[DataProvider('discountLimitProvider')]
    public function testCreate_DiscountAgainstTheLimit_IsRefusedOnlyAboveIt(array $fields, int $limit, bool $refused, ?float $averageOrder = 80.0): void
    {
        \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = $limit;
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::never())->method('add');

        try {
            $result = $this->service(auditLog: $audit, averageOrder: $averageOrder)->create(new CartRuleChanges($fields, [1 => 'Promo'], false), 1, 1, $this->call(false));
            self::assertFalse($refused, 'The cart rule should be refused.');
            self::assertArrayNotHasKey('over_limit', $result);
        } catch (ConflictException $e) {
            self::assertTrue($refused, $e->getMessage());
            self::assertStringContainsString('the new cart rule', $e->getMessage());
            self::assertStringContainsString('the limit of ' . $limit . ' %', $e->getMessage());
        }
    }

    public function testCreate_AmountAgainstTheAverageOrder_ReadsItOncePerCall(): void
    {
        $service = $this->service(averageOrder: 80.0);
        $service->create(new CartRuleChanges(['reduction_amount' => 30.0], [1 => 'Promo'], false), 1, 1, $this->call(false));
        $service->create(new CartRuleChanges(['reduction_amount' => 20.0], [1 => 'Promo'], false), 1, 1, $this->call(false));

        self::assertSame(1, $this->averageReads);
    }

    public function testCreate_AboveTheLimitConfirmed_CreatesItAndAudits(): void
    {
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::once())->method('add')->willReturn(8);

        $result = $this->service(auditLog: $audit)->create(new CartRuleChanges(['reduction_percent' => 70.0], [1 => 'Promo'], false), 1, 1, $this->call(true));

        self::assertSame(70.0, $result['over_limit'][0]['value_percent']);
    }

    public function testCreate_ConfirmedOverrideThatCannotBeAudited_RollsTheRuleBack(): void
    {
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::once())->method('add')->willReturn(null);

        try {
            $this->service(auditLog: $audit)->create(new CartRuleChanges(['reduction_percent' => 70.0], [1 => 'Promo'], false), 1, 1, $this->call(true));
            self::fail('A ToolException was expected.');
        } catch (ToolException $e) {
            self::assertStringContainsString('could not be recorded in the audit log', $e->getMessage());
        }

        // Audited only once the rule existed, and removed again since the override is not traced.
        self::assertCount(1, \CartRule::$deleted);
    }

    public function testCreate_ConfirmedButRefusedByTheMultistoreLink_LeavesNoOverride(): void
    {
        \Shop::$multistore = true;
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::never())->method('add');

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('nothing was created');

        $this->service(restrictToShopSucceeds: false, auditLog: $audit)->create(new CartRuleChanges(['reduction_percent' => 70.0], [1 => 'Promo'], false), 1, 1, $this->call(true));
    }

    public function testUpdate_NewPercentAboveTheLimit_IsRefused(): void
    {
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('cart rule #4 is above the limit of 50 %');

        $this->service()->update(4, new CartRuleChanges(self::DATES + ['reduction_percent' => 80.0], [1 => 'Promo'], false), 1, 1, new \Employee(5), $this->call(false));
    }

    private function call(bool $confirmed): GuardedCall
    {
        $context = new AuthContext(
            new Token(1, 5, 1, 'test', 'mcp_test', Capability::cases(), [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(5),
            1,
            1,
            new AccessReport(Capability::cases(), []),
            '127.0.0.1'
        );

        return new GuardedCall('cart_rule_create', $context, $confirmed);
    }

    private function service(bool $restrictToShopSucceeds = true, ?AuditLogRepository $auditLog = null, ?float $averageOrder = 80.0): CartRuleService
    {
        $repository = $this->createStub(CartRuleRepository::class);
        $repository->method('averageOrderValue')->willReturnCallback(function () use ($averageOrder): ?float {
            ++$this->averageReads;

            return $averageOrder;
        });
        $repository->method('idByCode')->willReturnCallback(static fn (string $code): int => 'TAKEN' === $code ? 3 : 0);
        $repository->method('cheapestCombination')->willReturnCallback(static fn (int $idProduct): int => 6 === $idProduct ? 12 : 0);
        $repository->method('restrictToShop')->willReturn($restrictToShopSucceeds);
        $repository->method('restrictedShopIds')->willReturn([1]);
        $repository->method('findRowInShop')->willReturn(null);
        $repository->method('findRow')->willReturnCallback(static fn (int $id): array => [
            'id_cart_rule' => $id, 'name' => 'Black Friday', 'code' => 'BF2026', 'description' => '', 'active' => 1,
            'date_from' => '2026-11-01 00:00:00', 'date_to' => '2026-12-01 00:00:00', 'quantity' => 1, 'quantity_per_user' => 1,
            'priority' => 1, 'partial_use' => 1, 'highlight' => 0, 'id_customer' => 0, 'minimum_amount' => 0,
            'minimum_amount_tax' => 0, 'minimum_amount_shipping' => 0, 'minimum_amount_currency' => 1,
            'country_restriction' => 0, 'carrier_restriction' => 0, 'group_restriction' => 0, 'cart_rule_restriction' => 0,
            'product_restriction' => 0, 'shop_restriction' => 0, 'free_shipping' => 0, 'reduction_percent' => 20,
            'reduction_amount' => 0, 'reduction_tax' => 0, 'reduction_currency' => 1, 'reduction_product' => 0,
            'reduction_exclude_special' => 0, 'gift_product' => 0, 'date_add' => '2026-11-19 10:00:00',
        ]);

        $catalog = $this->createStub(CatalogRepository::class);
        $catalog->method('productExistsInShop')->willReturnCallback(static fn (int $id): bool => $id < 100);

        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('languageIds')->willReturn([1]);
        $languages->method('languages')->willReturn([['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français']]);

        $customers = $this->createStub(CustomerRepository::class);
        $customers->method('isVisibleInShop')->willReturnCallback(static fn (int $id): bool => 2 === $id);

        $prices = $this->createStub(PriceReader::class);
        $prices->method('conversionRate')->willReturnCallback(static fn (int $id): ?float => [1 => 1.0, 2 => 1.1][$id] ?? null);
        $prices->method('regularPrice')->willReturnCallback(static fn (int $idProduct, bool $withTax, int $idProductAttribute = 0): ?float => match ([$idProduct, $idProductAttribute]) {
            [5, 0] => 40.0,
            // Product 6: 40 on its default combination, 15 on combination 12, its cheapest one.
            [6, 0] => 40.0,
            [6, 12] => 15.0,
            default => null,
        });
        $guard = new PriceGuard(new ModuleSettings(), $auditLog ?? $this->createStub(AuditLogRepository::class), $this->createStub(ModuleLogger::class));

        return new CartRuleService($repository, $catalog, $languages, $customers, $guard, $prices);
    }
}
