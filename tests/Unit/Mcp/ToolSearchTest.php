<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp;

use Mintfull\MintyMcpServer\Mcp\Compact\ToolSearch;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\Capability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolSearchTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function queryProvider(): iterable
    {
        yield 'english words' => ['update product price', 'product_update'];
        yield 'french order' => ['commandes en attente', 'orders_search'];
        yield 'french customer' => ['trouver un client', 'customers_search'];
        yield 'french product with accent' => ['modifier un produit', 'product_update'];
        yield 'stock' => ['inventaire', 'stock_update'];
        yield 'voucher synonym' => ['créer un code promo', 'cart_rule_create'];
        yield 'plural' => ['categories', 'categories_list'];
        yield 'prefix' => ['stat', 'stats_sales_summary'];
        yield 'exact name' => ['order_get', 'order_get'];
        yield 'french invoice' => ['générer la facture', 'order_generate_invoice'];
    }

    #[DataProvider('queryProvider')]
    public function testSearch_Query_PutsTheExpectedToolFirst(string $query, string $expected): void
    {
        $results = (new ToolSearch())->search($query, self::tools());

        self::assertNotSame([], $results);
        self::assertSame($expected, $results[0]['tool']->name);
    }

    public function testSearch_SameQueryTwice_GivesTheSameOrder(): void
    {
        $search = new ToolSearch();
        $first = array_map(static fn (array $result): string => $result['tool']->name, $search->search('order', self::tools(), 20));
        $second = array_map(static fn (array $result): string => $result['tool']->name, $search->search('order', array_reverse(self::tools()), 20));

        self::assertSame($first, $second);
    }

    public function testSearch_NoWordMatches_ReturnsNothing(): void
    {
        self::assertSame([], (new ToolSearch())->search('zzzz qqqq', self::tools()));
    }

    public function testSearch_EmptyOrStopWordsOnlyQuery_ListsReadToolsFirstThenByName(): void
    {
        $results = (new ToolSearch())->search('  le la the ', self::tools(), 3);

        self::assertSame(['categories_list', 'customers_search', 'order_get'], array_map(static fn (array $result): string => $result['tool']->name, $results));
    }

    public function testSearch_EqualScores_PutsReadOnlyToolsBeforeWriteTools(): void
    {
        $results = (new ToolSearch())->search('order', self::tools(), 20);

        self::assertSame('order_get', $results[0]['tool']->name);
    }

    public function testSearch_Limit_IsClampedBetweenOneAndTheMaximum(): void
    {
        $search = new ToolSearch();

        self::assertCount(1, $search->search('', self::tools(), 0));
        self::assertCount(count(self::tools()), $search->search('', self::tools(), 500));
    }

    public function testQueryWords_RemovesStopWordsAndAddsSynonyms(): void
    {
        $words = ToolSearch::queryWords('les commandes du client');

        self::assertCount(2, $words);
        self::assertContains('order', $words[0]);
        self::assertContains('customer', $words[1]);
    }

    public function testQueryWords_FrenchMonth_IsKeptWithItsSynonyms(): void
    {
        $words = ToolSearch::queryWords('ventes du mois');

        self::assertCount(2, $words);
        self::assertContains('month', $words[1]);
    }

    public function testWords_FrenchWordsEndingInS_AreNotCut(): void
    {
        self::assertSame(['mois', 'pays', 'prix', 'temps', 'cours'], ToolSearch::words('mois pays prix temps cours'));
    }

    public function testSearch_FrenchCountry_DoesNotBringUpPaymentTools(): void
    {
        $names = array_map(static fn (array $result): string => $result['tool']->name, (new ToolSearch())->search('pays', self::tools(), 20));

        self::assertNotContains('order_add_payment', $names);
    }

    public function testQueryWords_FrenchGenerate_IsACreateSynonym(): void
    {
        self::assertContains('create', ToolSearch::queryWords('générer')[0]);
    }

    public function testWords_NormalisesAccentsCaseAndPlurals(): void
    {
        self::assertSame(['category', 'reduction', 'category', 'price'], ToolSearch::words('Catégories RÉDUCTIONS, categories_prices'));
    }

    /**
     * @return list<ToolDefinition>
     */
    private static function tools(): array
    {
        $tool = static fn (string $name, string $title, string $description, bool $readOnly = true): ToolDefinition => new ToolDefinition(
            $name,
            $title,
            $description,
            [],
            [],
            Capability::PRODUCTS_READ,
            static fn (): array => [],
            readOnly: $readOnly
        );

        return [
            $tool('product_update', 'Update a product', 'Change the name, price, status or texts of one product.', false),
            $tool('products_search', 'Search products', 'Find products by name, reference or category.'),
            $tool('orders_search', 'Search orders', 'Find orders by status, date, customer or amount, e.g. orders awaiting shipment.'),
            $tool('order_get', 'Order details', 'Read one order with its products, payments and history.'),
            $tool('customers_search', 'Search customers', 'Find customers by name, email or company.'),
            $tool('stock_update', 'Change stock', 'Set or add to the stock quantity of a product or combination.', false),
            $tool('cart_rule_create', 'Create a cart rule', 'Create a voucher or an automatic discount.', false),
            $tool('categories_list', 'List categories', 'The category tree with names and positions.'),
            $tool('stats_sales_summary', 'Sales summary', 'Revenue, orders and average basket over a period.'),
            $tool('order_generate_invoice', 'Generate an invoice', 'Create the invoice of an order that has none yet.', false),
            $tool('order_add_payment', 'Add a payment', 'Record a payment received for an order.', false),
        ];
    }
}
