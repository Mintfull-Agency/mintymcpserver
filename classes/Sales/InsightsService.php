<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Sales;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Repository\StatsRepository;
use Mintfull\MintyMcpServer\Service\StatsService;
use Mintfull\MintyMcpServer\Support\Money;

/**
 * What visitors look for and look at, what does not sell, and the health of the category tree.
 */
class InsightsService
{
    private const SAMPLE_SIZE = 20;

    public function __construct(
        private readonly InsightsRepository $insights,
        private readonly StatsRepository $stats,
        private readonly StatsModules $modules,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function searchTerms(?string $dateFrom, ?string $dateTo, int $minSearches, bool $noResultsOnly, int $idShop, int $limit, int $offset): array
    {
        // The statssearch table only exists while the module is installed (it is dropped on uninstall).
        if (!$this->modules->isInstalled(StatsModules::SEARCH)) {
            throw new ConflictException(
                'Shop searches are not recorded on this shop: the "Shop search" statistics module (statssearch) is not installed.',
                'Do not read this as "nobody searched". Ask the merchant to install and enable "Shop search" (statssearch) in Modules: searches are recorded from then on.'
            );
        }
        $recording = $this->modules->isActive(StatsModules::SEARCH);

        [$from, $to, $days] = StatsService::period($dateFrom, $dateTo);
        $minWordLength = $this->modules->minWordLength();
        $found = $this->insights->searchTerms($from, $to, $idShop, $minWordLength, $minSearches, $noResultsOnly, $limit, $offset);

        $result = [
            'period' => self::period($from, $to, $days),
            'searches_recorded' => $recording,
            'min_searches' => $minSearches,
            'no_results_only' => $noResultsOnly,
            'definitions' => sprintf(
                'searches = how many times the term was typed; results = the most products a search found in the period (0: the catalog '
                . 'has nothing for it). Terms shorter than %d characters (minimum word length of Shop Parameters > Search) are left out.',
                $minWordLength
            ),
            'terms' => array_map(static fn (array $row): array => [
                'keywords' => (string) $row['keywords'],
                'searches' => (int) $row['searches'],
                'results' => (int) $row['results'],
                'last_searched' => (string) $row['last_searched'],
            ], $found['rows']),
            'returned' => count($found['rows']),
            'total_count' => $found['total'],
            'offset' => $offset,
        ];
        if (!$recording) {
            $result['note'] = 'The "Shop search" module (statssearch) is disabled on this shop: searches are not being recorded right now, '
                . 'so the terms only cover the time it was enabled during the period.';
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function viewedNotSold(?string $dateFrom, ?string $dateTo, int $minViews, bool $includeSold, ?int $idCategory, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $installed = $this->modules->isInstalled(StatsModules::DATA);
        if (!$installed && !$this->insights->hasPageViews($idShop)) {
            throw new ConflictException(
                'Product page views are not recorded on this shop: the "Data mining for statistics" module (statsdata) is not installed.',
                'Do not read this as "nobody looked". Ask the merchant to install statsdata and switch on "Save global page views" in its settings: views are recorded from then on.'
            );
        }

        [$from, $to, $days] = StatsService::period($dateFrom, $dateTo);
        $recording = $installed && $this->modules->isActive(StatsModules::DATA) && $this->modules->pageViewsSaved();
        $found = $this->insights->viewedProducts($from, $to, $idShop, $idLang, $minViews, $includeSold, $idCategory, $limit, $offset);

        $result = [
            'period' => self::period($from, $to, $days),
            'page_views_recorded' => $recording,
            'include_sold' => $includeSold,
            'definitions' => 'page_views = product page views in the period; quantity_sold and revenue_tax_excl = valid orders of the period, '
                . 'in the shop default currency; conversion_rate = units sold per view.',
            'products' => array_map(static function (array $row): array {
                $views = (int) $row['page_views'];
                $sold = (int) $row['quantity_sold'];

                return [
                    'product_id' => (int) $row['id_product'],
                    'name' => (string) $row['name'],
                    'reference' => (string) $row['reference'],
                    'active' => (bool) $row['active'],
                    'page_views' => $views,
                    'quantity_sold' => $sold,
                    'revenue_tax_excl' => Money::round($row['revenue_tax_excl']),
                    'conversion_rate' => $views > 0 ? round($sold / $views, 4) : null,
                    'quantity_in_stock' => (int) $row['quantity'],
                ];
            }, $found['rows']),
            'returned' => count($found['rows']),
            'total_count' => $found['total'],
            'offset' => $offset,
        ];
        if (!$recording) {
            $result['note'] = 'Page views are not being saved right now (statsdata disabled or "Save global page views" off): '
                . 'page_views only count the time recording was on during the period. Sales are complete.';
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function unsold(?string $dateFrom, ?string $dateTo, int $minQuantity, ?int $idCategory, int $idShop, int $idLang, int $limit, int $offset): array
    {
        if ((null === $dateFrom) !== (null === $dateTo)) {
            throw new InvalidArgumentsException(
                'Give both date_from and date_to, or neither (never sold at all).',
                null,
                ['date_from' => 'with date_to', 'date_to' => 'with date_from']
            );
        }

        $from = $to = null;
        $period = null;
        if (null !== $dateFrom) {
            [$from, $to, $days] = StatsService::period($dateFrom, $dateTo);
            $period = self::period($from, $to, $days);
        }

        $found = $this->insights->unsoldProducts($from, $to, $idShop, $idLang, $minQuantity, $idCategory, $limit, $offset);

        return [
            'period' => $period,
            'definitions' => (null === $period ? 'Active products no valid order ever bought' : 'Active products no valid order bought in the period (products added to the shop during the period left out)')
                . sprintf(', with at least %d units in stock. stock_value_tax_excl = quantity x cost price, null when no cost price is set; ', $minQuantity)
                . 'amounts in the shop default currency.',
            'products' => array_map(static fn (array $row): array => [
                'product_id' => (int) $row['id_product'],
                'name' => (string) $row['name'],
                'reference' => (string) $row['reference'],
                'quantity' => (int) $row['quantity'],
                'price_tax_excl' => Money::round($row['price']),
                'wholesale_price' => (float) $row['wholesale_price'] > 0 ? Money::round($row['wholesale_price']) : null,
                'stock_value_tax_excl' => null === $row['stock_value'] ? null : Money::round($row['stock_value']),
                'date_add' => (string) $row['date_add'],
                'last_sold' => null === $row['last_sold'] ? null : (string) $row['last_sold'],
            ], $found['rows']),
            'returned' => count($found['rows']),
            'total_count' => $found['total'],
            'offset' => $offset,
            'total_stock_value_tax_excl' => Money::round($found['stock_value']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function categoryKpis(?string $dateFrom, ?string $dateTo, int $idShop, int $idLang): array
    {
        [$from, $to, $days] = StatsService::period($dateFrom, $dateTo);
        $counts = $this->insights->categoryCounts($idShop, $idLang);
        $category = static fn (array $row): array => [
            'category_id' => (int) $row['id_category'],
            'name' => (string) $row['name'],
        ];

        return [
            'categories' => $counts['categories'],
            'disabled' => $counts['disabled'],
            'empty' => $counts['empty'],
            'without_description' => $counts['without_description'],
            'products_per_category' => $counts['categories'] > 0 ? round($counts['product_links'] / $counts['categories'], 1) : 0.0,
            'empty_sample' => array_map($category, $this->insights->categorySample('empty', $idShop, $idLang, self::SAMPLE_SIZE)),
            'without_description_sample' => array_map($category, $this->insights->categorySample('without_description', $idShop, $idLang, self::SAMPLE_SIZE)),
            'largest' => array_map(static fn (array $row): array => $category($row) + ['products' => (int) $row['products']], $this->insights->largestCategories($idShop, $idLang, 10)),
            'top_by_revenue' => [
                'period' => self::period($from, $to, $days),
                'categories' => array_map(static fn (array $row): array => [
                    'category_id' => (int) $row['id_category'],
                    'name' => (string) $row['name'],
                    'revenue_tax_excl' => Money::round($row['revenue_tax_excl']),
                    'quantity' => (int) $row['quantity'],
                    'orders' => (int) $row['orders'],
                ], $this->stats->topCategories($from, $to, $idShop, $idLang, 5)),
            ],
            'definitions' => 'Categories of this shop, the root left out (Home counted). empty = no product of this shop associated with it. '
                . 'products_per_category = product associations / categories. top_by_revenue: valid orders of the period by product default category, '
                . 'tax excluded, in the shop default currency (stats_top_categories gives more).',
        ];
    }

    /**
     * @return array{from: string, to: string, days: int}
     */
    private static function period(string $from, string $to, int $days): array
    {
        return ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10), 'days' => $days];
    }
}
