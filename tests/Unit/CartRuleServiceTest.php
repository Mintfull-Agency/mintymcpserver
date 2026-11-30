<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Dto\CartRuleChanges;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Repository\CartRuleRepository;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Service\CartRuleService;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CartRuleServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        \Shop::$multistore = false;
        \CartRule::$deleted = [];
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

    private function service(bool $restrictToShopSucceeds = true): CartRuleService
    {
        $repository = $this->createStub(CartRuleRepository::class);
        $repository->method('idByCode')->willReturnCallback(static fn (string $code): int => 'TAKEN' === $code ? 3 : 0);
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

        return new CartRuleService($repository, $catalog, $languages, $customers);
    }
}
