<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Repository\StatsRepository;
use Mintfull\MintyMcpServer\Sales\AbandonedCartFilter;
use Mintfull\MintyMcpServer\Sales\AbandonedCartService;
use Mintfull\MintyMcpServer\Sales\InsightsRepository;
use Mintfull\MintyMcpServer\Sales\InsightsService;
use Mintfull\MintyMcpServer\Sales\StatsModules;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Sales opportunities: abandoned carts, what visitors search and look at without buying,
 * products that do not sell, and the health of the category tree. Read only.
 */
final class SalesInsightTools implements ToolProviderInterface
{
    public function __construct(
        private readonly AbandonedCartService $carts,
        private readonly InsightsService $insights,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(
            AbandonedCartService::create($db),
            new InsightsService(new InsightsRepository($db), new StatsRepository($db), new StatsModules()),
            new LanguageResolver()
        );
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'carts_list_abandoned',
                'Abandoned carts',
                'Carts of this shop holding products that never became an order, newest first: created in the period (30 days by default) '
                . 'and more than older_than_hours ago (24, the back office rule). Customer accounts, guest checkouts and anonymous visitors '
                . 'included. Each cart gives its products and an estimated value at catalog price. Customer last names and emails are '
                . 'masked unless this connection holds personal_data.read. Read only: nothing is sent to the customers.',
                Schema::period() + [
                    'older_than_hours' => Schema::integer(sprintf('Minimum age of a cart, in hours (default %d).', AbandonedCartService::DEFAULT_AGE_HOURS), 1, AbandonedCartService::MAX_AGE_HOURS),
                    'customer_type' => Schema::enum(AbandonedCartFilter::CUSTOMER_TYPES, 'registered accounts, guest checkouts, anonymous visitors (no account), or any (default).'),
                    'customer_id' => Schema::id('Only the carts of this customer.'),
                    'language' => Schema::language(),
                ] + Schema::pagination(),
                [],
                Capability::CARTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->abandonedCarts($args, $ctx)
            ),
            new ToolDefinition(
                'stats_search_terms',
                'Shop search terms',
                'What visitors typed in the shop search box over a period (30 days by default), most searched first, with the number of '
                . 'products each search found: no_results_only shows what customers want and the catalog lacks. Needs the "Shop search" '
                . 'statistics module (statssearch): without it the call is refused, since nothing is recorded; the answer says when it is disabled.',
                Schema::period() + [
                    'min_searches' => Schema::integer('Only the terms searched at least this many times (default 1).', 1),
                    'no_results_only' => Schema::boolean('Only the terms that found no product (default false).'),
                ] + Schema::pagination(),
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->insights->searchTerms(
                    $args->date('date_from'),
                    $args->date('date_to'),
                    (int) $args->int('min_searches', 1, 1, 1000000),
                    (bool) $args->bool('no_results_only', false),
                    $ctx->idShop,
                    $args->limit(),
                    $args->offset()
                )
            ),
            new ToolDefinition(
                'stats_viewed_not_sold',
                'Products viewed but not sold',
                'Products whose page was viewed over a period (30 days by default) but that no valid order bought, most viewed first: '
                . 'candidates for a better page, price or stock. include_sold true lists every viewed product with its conversion rate. '
                . 'Needs the page views of the "Data mining for statistics" module (statsdata); the answer says when they are not being recorded.',
                Schema::period() + [
                    'min_page_views' => Schema::integer('Only the products viewed at least this many times (default 1).', 1),
                    'include_sold' => Schema::boolean('Also list the viewed products that sold (default false).'),
                    'category_id' => Schema::id('Only the products associated with this category.'),
                    'language' => Schema::language(),
                ] + Schema::pagination(),
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->viewedNotSold($args, $ctx)
            ),
            new ToolDefinition(
                'stats_unsold_products',
                'Products that do not sell',
                'Active products of this shop that no valid order bought over a period, or ever when no period is given, with their stock '
                . 'and its value at cost price, the most costly dormant stock first. By default only products with stock (min_quantity 1).',
                [
                    'date_from' => Schema::date('First day of the period (inclusive), with date_to. Omit both for "never sold".'),
                    'date_to' => Schema::date('Last day of the period (inclusive), with date_from.'),
                    'min_quantity' => Schema::integer('Only the products with at least this quantity in stock (default 1, 0 for all).', 0),
                    'category_id' => Schema::id('Only the products associated with this category.'),
                    'language' => Schema::language(),
                ] + Schema::pagination(),
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->unsold($args, $ctx)
            ),
            new ToolDefinition(
                'stats_category_kpis',
                'Category KPIs',
                'Health of the category tree of this shop: number of categories, disabled, empty (no product), without description, '
                . 'products per category, the largest categories, and the top categories by revenue over a period (30 days by default), '
                . 'with samples of the empty and undescribed ones to fix.',
                Schema::period() + ['language' => Schema::language()],
                [],
                Capability::STATS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->categoryKpis($args, $ctx)
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function abandonedCarts(Args $args, AuthContext $ctx): array
    {
        $dateFrom = $args->date('date_from');
        $dateTo = $args->date('date_to');
        $age = (int) $args->int('older_than_hours', AbandonedCartService::DEFAULT_AGE_HOURS, 1, AbandonedCartService::MAX_AGE_HOURS);
        $customerType = (string) $args->enum('customer_type', AbandonedCartFilter::CUSTOMER_TYPES, 'any');
        $idCustomer = $args->int('customer_id', null, 1);
        $limit = $args->limit();
        $offset = $args->offset();
        $idLang = $this->idLang($args, $ctx);

        return $this->withLanguage($ctx, $idLang, $this->carts->list(
            $dateFrom,
            $dateTo,
            $age,
            $customerType,
            $idCustomer,
            $ctx->canReadPersonalData(),
            $ctx->idShop,
            $idLang,
            $limit,
            $offset
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function viewedNotSold(Args $args, AuthContext $ctx): array
    {
        $dateFrom = $args->date('date_from');
        $dateTo = $args->date('date_to');
        $minViews = (int) $args->int('min_page_views', 1, 1, 1000000000);
        $includeSold = (bool) $args->bool('include_sold', false);
        $idCategory = $args->int('category_id', null, 1);
        $limit = $args->limit();
        $offset = $args->offset();
        $idLang = $this->idLang($args, $ctx);

        return $this->withLanguage($ctx, $idLang, $this->insights->viewedNotSold(
            $dateFrom,
            $dateTo,
            $minViews,
            $includeSold,
            $idCategory,
            $ctx->idShop,
            $idLang,
            $limit,
            $offset
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function unsold(Args $args, AuthContext $ctx): array
    {
        $dateFrom = $args->date('date_from');
        $dateTo = $args->date('date_to');
        $minQuantity = (int) $args->int('min_quantity', 1, 0, 1000000000);
        $idCategory = $args->int('category_id', null, 1);
        $limit = $args->limit();
        $offset = $args->offset();
        $idLang = $this->idLang($args, $ctx);

        return $this->withLanguage($ctx, $idLang, $this->insights->unsold(
            $dateFrom,
            $dateTo,
            $minQuantity,
            $idCategory,
            $ctx->idShop,
            $idLang,
            $limit,
            $offset
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryKpis(Args $args, AuthContext $ctx): array
    {
        $dateFrom = $args->date('date_from');
        $dateTo = $args->date('date_to');
        $idLang = $this->idLang($args, $ctx);

        return $this->withLanguage($ctx, $idLang, $this->insights->categoryKpis($dateFrom, $dateTo, $ctx->idShop, $idLang));
    }

    private function idLang(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language', null, 8), $ctx->idShop, $ctx->idLang);
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function withLanguage(AuthContext $ctx, int $idLang, array $result): array
    {
        return $result + ['language' => $this->languages->isoCode($idLang, $ctx->idShop)];
    }
}
