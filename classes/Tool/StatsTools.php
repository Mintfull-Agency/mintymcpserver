<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\StatsService;
use Mintfull\MintyMcpServer\Support\Args;

final class StatsTools implements ToolProviderInterface
{
    private const DIMENSIONS = ['order_state', 'payment_method', 'carrier', 'country', 'currency', 'cart_rule'];

    public function __construct(private readonly StatsService $stats)
    {
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'stats_sales_summary',
                'Sales summary',
                'Key sales figures for a period (30 days by default): revenue, valid orders, average order value, units sold, '
                . 'buying customers, first-time buyers, new accounts, shipping and discounts. Compares with the previous period of '
                . 'the same length by default. Amounts in the shop default currency.',
                Schema::period() + [
                    'compare' => Schema::boolean('Compare with the previous period (true by default).'),
                ],
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->stats->summary(
                    $args->date('date_from'),
                    $args->date('date_to'),
                    (bool) $args->bool('compare', true),
                    $ctx->idShop
                )
            ),
            new ToolDefinition(
                'stats_sales_timeseries',
                'Sales over time',
                'Revenue, valid orders, average order value and buying customers per day, ISO week or month, to draw trends.',
                Schema::period() + [
                    'granularity' => Schema::enum(['day', 'week', 'month'], 'Bucket size, day by default.'),
                ],
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->stats->timeseries(
                    $args->date('date_from'),
                    $args->date('date_to'),
                    (string) $args->enum('granularity', ['day', 'week', 'month'], 'day'),
                    $ctx->idShop
                )
            ),
            new ToolDefinition(
                'stats_top_products',
                'Best-selling products',
                'Best-selling products over a period, by revenue (tax excluded) or by quantity.',
                Schema::period() + [
                    'order_by' => Schema::enum(['revenue', 'quantity'], 'Ranking criterion, revenue by default.'),
                    'limit' => Schema::integer('Number of products (1-100, default 10).', 1, 100),
                ],
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->stats->topProducts(
                    $args->date('date_from'),
                    $args->date('date_to'),
                    (string) $args->enum('order_by', ['revenue', 'quantity'], 'revenue'),
                    (int) $args->int('limit', 10, 1, 100),
                    $ctx->idShop,
                    $ctx->idLang
                )
            ),
            new ToolDefinition(
                'stats_top_categories',
                'Best-selling categories',
                'Revenue per product default category over a period.',
                Schema::period() + [
                    'limit' => Schema::integer('Number of categories (1-100, default 10).', 1, 100),
                ],
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->stats->topCategories(
                    $args->date('date_from'),
                    $args->date('date_to'),
                    (int) $args->int('limit', 10, 1, 100),
                    $ctx->idShop,
                    $ctx->idLang
                )
            ),
            new ToolDefinition(
                'stats_top_customers',
                'Best customers',
                'Customers ranked by revenue over a period. Without customers.read only customer ids and amounts are returned; '
                . 'names and emails are masked unless this connection holds personal_data.read.',
                Schema::period() + [
                    'limit' => Schema::integer('Number of customers (1-100, default 10).', 1, 100),
                ],
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->stats->topCustomers(
                    $args->date('date_from'),
                    $args->date('date_to'),
                    (int) $args->int('limit', 10, 1, 100),
                    $ctx->idShop,
                    $ctx->canReadPersonalData(),
                    $ctx->can(Capability::CUSTOMERS_READ)
                )
            ),
            new ToolDefinition(
                'stats_sales_breakdown',
                'Sales breakdown',
                'Orders and revenue over a period split by order status, payment method, carrier, delivery country, currency '
                . 'or cart rule (with the discount granted).',
                ['dimension' => Schema::enum(self::DIMENSIONS, 'How to split the sales.')] + Schema::period(),
                ['dimension'],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->stats->breakdown(
                    $args->requireEnum('dimension', self::DIMENSIONS),
                    $args->date('date_from'),
                    $args->date('date_to'),
                    $ctx->idShop,
                    $ctx->idLang
                )
            ),
            new ToolDefinition(
                'stats_catalog_summary',
                'Catalog summary',
                'Catalog health: products enabled or disabled, out of stock, low stock, units in stock and stock value at cost price.',
                ['low_stock_threshold' => Schema::integer('Stock level considered low (default 5).', 0)],
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->stats->catalog(
                    (int) $args->int('low_stock_threshold', 5, 0, 1000000),
                    $ctx->idShop
                )
            ),
        ];
    }
}
