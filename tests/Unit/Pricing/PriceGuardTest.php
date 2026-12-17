<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Pricing;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\LimitBreach;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PriceGuardTest extends TestCase
{
    private AuditLogRepository&MockObject $auditLog;
    private PriceGuard $guard;

    /** @var array<string, mixed> */
    private array $backup = [];

    protected function setUp(): void
    {
        $this->backup = \Configuration::$values;
        $this->auditLog = $this->createMock(AuditLogRepository::class);
        $this->guard = new PriceGuard(new ModuleSettings(), $this->auditLog, $this->createStub(ModuleLogger::class));
    }

    protected function tearDown(): void
    {
        \Configuration::$values = $this->backup;
    }

    /**
     * @return iterable<string, array{int|null, float|null, bool}>
     */
    public static function discountProvider(): iterable
    {
        yield 'below the limit' => [50, 40.0, false];
        yield 'at the limit' => [50, 50.0, false];
        yield 'just above the limit' => [50, 50.01, true];
        yield 'above the limit' => [50, 60.0, true];
        yield 'not set: 50 % by default' => [null, 60.0, true];
        yield 'not set, within the default' => [null, 45.0, false];
        yield 'limit 0: no limit' => [0, 100.0, false];
        yield 'not measurable' => [10, null, false];
    }

    #[DataProvider('discountProvider')]
    public function testDiscount_AgainstTheLimit_IsABreachOnlyAboveIt(?int $limit, ?float $percent, bool $breach): void
    {
        $this->limits($limit, null);

        $result = $this->guard->discount(1, 'product #3', $percent);

        self::assertSame($breach, null !== $result);
        if (null !== $result) {
            self::assertSame(LimitBreach::DISCOUNT, $result->limitName);
            self::assertSame($limit ?? ModuleSettings::DEFAULT_MAX_DISCOUNT_PERCENT, $result->limit);
        }
    }

    /**
     * @return iterable<string, array{int, float, float, bool, float|null}>
     */
    public static function priceChangeProvider(): iterable
    {
        yield 'increase below the limit' => [50, 20.0, 29.0, false, null];
        yield 'increase at the limit' => [50, 20.0, 30.0, false, null];
        yield 'increase above the limit' => [50, 20.0, 31.0, true, 55.0];
        yield 'decrease below the limit' => [50, 20.0, 12.0, false, null];
        yield 'decrease at the limit' => [50, 20.0, 10.0, false, null];
        yield 'decrease above the limit' => [50, 20.0, 9.0, true, 55.0];
        yield 'down to 0' => [50, 20.0, 0.0, true, 100.0];
        yield 'limit 0: no limit' => [0, 20.0, 200.0, false, null];
        yield 'from 0: no ratio, not measured' => [50, 0.0, 200.0, false, null];
        yield 'wider limit for rises' => [200, 20.0, 59.0, false, null];
    }

    #[DataProvider('priceChangeProvider')]
    public function testPriceChange_UpOrDown_IsABreachOnlyAboveTheLimit(int $limit, float $before, float $after, bool $breach, ?float $value): void
    {
        $this->limits(null, $limit);

        $result = $this->guard->priceChange(1, 'product #3', $before, $after);

        self::assertSame($breach, null !== $result);
        if (null !== $result) {
            self::assertSame(LimitBreach::PRICE_CHANGE, $result->limitName);
            self::assertEqualsWithDelta($value, $result->value, 0.0001);
            self::assertStringContainsString('Maximum price change (%)', $result->describe());
        }
    }

    /**
     * @return iterable<string, array{float, float, float|null}>
     */
    public static function percentOffProvider(): iterable
    {
        yield 'amount of 10 on 40' => [40.0, 30.0, 25.0];
        yield 'fixed price under the price' => [50.0, 20.0, 60.0];
        yield 'fixed price above the price: no discount' => [20.0, 25.0, 0.0];
        yield 'down to 0' => [12.0, 0.0, 100.0];
        yield 'no price to compare with' => [0.0, 0.0, null];
    }

    #[DataProvider('percentOffProvider')]
    public function testPercentOff_AmountOrFixedPrice_IsMeasuredAgainstTheRegularPrice(float $regular, float $final, ?float $expected): void
    {
        $percent = PriceGuard::percentOff($regular, $final);

        null === $expected ? self::assertNull($percent) : self::assertEqualsWithDelta($expected, $percent, 0.0001);
    }

    public function testEnforce_NotConfirmed_RefusesWithTheValueTheLimitAndTheSetting(): void
    {
        $this->auditLog->expects(self::never())->method('add');
        $breach = new LimitBreach(LimitBreach::DISCOUNT, 'product #3', 60.0, 50);

        try {
            $this->guard->enforce([$breach], new GuardedCall('specific_price_create', self::context(), false));
            self::fail('The write should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('60 %', $e->getMessage());
            self::assertStringContainsString('limit of 50 %', $e->getMessage());
            self::assertStringContainsString('"Maximum discount (%)"', $e->getMessage());
            self::assertStringContainsString('Nothing was saved', $e->getMessage());
            self::assertStringContainsString('confirm_over_limit true', (string) $e->hint());
            self::assertStringContainsString('run the dry run again with confirm_over_limit true first', (string) $e->hint());
            self::assertArrayHasKey(PriceGuard::CONFIRM_ARGUMENT, $e->fields());
        }
    }

    public function testEnforce_Confirmed_RecordsTheOverrideInTheAuditLog(): void
    {
        $entries = [];
        $this->auditLog->expects(self::once())->method('add')->willReturnCallback(static function (AuditEntry $entry) use (&$entries): int {
            $entries[] = $entry;

            return 12;
        });

        $this->guard->enforce(
            [new LimitBreach(LimitBreach::PRICE_CHANGE, 'product #3', 70.0, 50, 20.0, 34.0)],
            new GuardedCall('product_update', self::context(), true)
        );

        self::assertCount(1, $entries);
        self::assertSame(PriceGuard::AUDIT_EVENT, $entries[0]->tool);
        self::assertSame(AuditEntry::STATUS_OK, $entries[0]->status);
        self::assertSame(5, $entries[0]->idEmployee);
        self::assertSame(1, $entries[0]->idShop);
        self::assertStringContainsString('product_update: confirm_over_limit', (string) $entries[0]->message);
        self::assertStringContainsString('"value_percent":70', (string) $entries[0]->arguments);
    }

    public function testEnforce_ConfirmedButTheAuditLogFails_SavesNothing(): void
    {
        $this->auditLog->method('add')->willReturn(null);

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('could not be recorded in the audit log');

        $this->guard->enforce([new LimitBreach(LimitBreach::DISCOUNT, 'product #3', 60.0, 50)], new GuardedCall('cart_rule_create', self::context(), true));
    }

    public function testEnforce_WithinTheLimits_NeitherRefusesNorAudits(): void
    {
        $this->auditLog->expects(self::never())->method('add');

        $this->guard->enforce([], new GuardedCall('cart_rule_create', self::context(), false));

        self::assertSame([], PriceGuard::report([], false));
    }

    public function testReport_DryRun_TellsWhetherTheWriteWouldBeRefused(): void
    {
        $breach = new LimitBreach(LimitBreach::DISCOUNT, 'product #3', 60.0, 50);

        $refused = PriceGuard::report([$breach], false);
        $confirmed = PriceGuard::report([$breach], true);

        self::assertSame([['subject' => 'product #3', 'limit' => 'max_discount', 'setting' => 'Maximum discount (%)', 'value_percent' => 60.0, 'limit_percent' => 50]], $refused['over_limit']);
        self::assertStringContainsString('refused', $refused['limit_warning'] ?? '');
        self::assertStringContainsString('run the dry run again with confirm_over_limit true first', $refused['limit_warning'] ?? '');
        self::assertStringNotContainsString('dry run again', $confirmed['limit_warning'] ?? '');
        self::assertStringContainsString('audit log', $confirmed['limit_warning'] ?? '');
    }

    private function limits(?int $discount, ?int $priceChange): void
    {
        unset(\Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT], \Configuration::$values[ModuleSettings::KEY_MAX_PRICE_CHANGE_PERCENT]);
        if (null !== $discount) {
            \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = (string) $discount;
        }
        if (null !== $priceChange) {
            \Configuration::$values[ModuleSettings::KEY_MAX_PRICE_CHANGE_PERCENT] = (string) $priceChange;
        }
    }

    private static function context(): AuthContext
    {
        $employee = new \Employee(5);

        return new AuthContext(
            new Token(1, 5, 1, 'test', 'mcp_test', Capability::cases(), [], null, null, null, null, new \DateTimeImmutable()),
            $employee,
            1,
            1,
            new AccessReport(Capability::cases(), []),
            '127.0.0.1'
        );
    }

    /**
     * @return iterable<string, array{array<int, int>, int|list<int>, int}>
     */
    public static function lowestLimitProvider(): iterable
    {
        yield 'one shop: its limit' => [[1 => 50, 2 => 20, 3 => 0], 1, 50];
        yield 'every shop: the lowest set' => [[1 => 50, 2 => 20, 3 => 0], PriceGuard::ALL_SHOPS, 20];
        yield 'several shops: the lowest of them' => [[1 => 50, 2 => 20, 3 => 0], [1, 3], 50];
        yield 'a shop without limit among others' => [[1 => 0, 2 => 70, 3 => 0], PriceGuard::ALL_SHOPS, 70];
        yield 'every shop without limit: none' => [[1 => 0, 2 => 0, 3 => 0], PriceGuard::ALL_SHOPS, 0];
    }

    /**
     * @param array<int, int> $limits
     * @param int|list<int> $shops
     */
    #[DataProvider('lowestLimitProvider')]
    public function testDiscountLimit_SeveralShops_IsTheLowestSet(array $limits, int|array $shops, int $expected): void
    {
        $settings = $this->createStub(ModuleSettings::class);
        $settings->method('maxDiscountPercent')->willReturnCallback(static fn (int $idShop): int => $limits[$idShop] ?? 50);
        $settings->method('maxPriceChangePercent')->willReturnCallback(static fn (int $idShop): int => $limits[$idShop] ?? 50);
        $guard = new PriceGuard($settings, $this->auditLog, $this->createStub(ModuleLogger::class), static fn (): array => [1, 2, 3]);

        self::assertSame($expected, $guard->discountLimit($shops));
        self::assertSame($expected, $guard->priceChangeLimit($shops));
        $breach = $guard->discount($shops, 'product #3', 60.0);
        self::assertSame($expected > 0 && $expected < 60, null !== $breach);
    }

    public function testDiscountLimit_EveryShopButNoShopListed_ReadsTheGlobalValueNotNoLimit(): void
    {
        \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = 30;
        $guard = new PriceGuard(new ModuleSettings(), $this->auditLog, $this->createStub(ModuleLogger::class), static fn (): array => []);

        self::assertSame(30, $guard->discountLimit(PriceGuard::ALL_SHOPS));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function unmeasuredProvider(): iterable
    {
        yield 'a limit is set: confirmation needed' => [50, true];
        yield 'no limit: nothing to confirm' => [0, false];
    }

    #[DataProvider('unmeasuredProvider')]
    public function testUnmeasured_DiscountWithoutReference_NeedsConfirmationWhenALimitIsSet(int $limit, bool $breach): void
    {
        \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = $limit;

        $result = $this->guard->unmeasured(1, 'the new cart rule', 'no order to compare the amount with');

        self::assertSame($breach, null !== $result);
        if (null !== $result) {
            self::assertNull($result->toArray()['value_percent']);
            self::assertSame('no order to compare the amount with', $result->toArray()['not_measured']);
            self::assertStringContainsString('cannot be measured against the limit of 50 %', $result->describe());
            self::assertStringContainsString('It needs confirm_over_limit.', PriceGuard::refusal([$result])->getMessage());
        }
    }

    public function testAuditDetails_ManyLongBreaches_StaysValidJsonWithinTheColumn(): void
    {
        $breaches = [];
        for ($i = 1; $i <= 40; ++$i) {
            $breaches[] = new LimitBreach(LimitBreach::DISCOUNT, str_repeat('combination of a long product name ', 4) . '#' . $i, 60.0, 50);
        }

        $json = (string) PriceGuard::auditDetails('specific_prices_bulk_create', $breaches);
        $details = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertLessThanOrEqual(AuditLogRepository::MAX_ARGUMENTS_LENGTH, mb_strlen($json));
        self::assertSame(40, $details['count']);
        self::assertNotEmpty($details['breaches']);
        self::assertSame(40 - count($details['breaches']), $details['not_listed']);
    }

    public function testAuditDetails_FewBreaches_ListsThemAll(): void
    {
        $details = json_decode((string) PriceGuard::auditDetails('cart_rule_create', [new LimitBreach(LimitBreach::DISCOUNT, 'product #3', 60.0, 50)]), true);

        self::assertCount(1, $details['breaches']);
        self::assertSame(0, $details['not_listed']);
    }
}
