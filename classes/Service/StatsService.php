<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Repository\StatsRepository;
use Mintfull\MintyMcpServer\Support\Money;
use Mintfull\MintyMcpServer\Support\PersonalDataMasker;

class StatsService
{
    public const MAX_PERIOD_DAYS = 1100;

    public function __construct(private readonly StatsRepository $stats)
    {
    }

    /**
     * Resolves an inclusive period of whole days, 30 days back from today by default.
     *
     * @return array{0: string, 1: string, 2: int} [from datetime, to datetime, number of days]
     */
    public static function period(?string $dateFrom, ?string $dateTo): array
    {
        $to = new \DateTimeImmutable($dateTo ?? 'today');
        $from = new \DateTimeImmutable($dateFrom ?? $to->modify('-29 days')->format('Y-m-d'));

        if ($from > $to) {
            throw new InvalidArgumentsException('date_from must be before or equal to date_to.');
        }

        $days = (int) $from->diff($to)->days + 1;
        if ($days > self::MAX_PERIOD_DAYS) {
            throw new InvalidArgumentsException(sprintf('The period cannot exceed %d days.', self::MAX_PERIOD_DAYS));
        }

        return [$from->format('Y-m-d 00:00:00'), $to->format('Y-m-d 23:59:59'), $days];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(?string $dateFrom, ?string $dateTo, bool $compare, int $idShop): array
    {
        [$from, $to, $days] = self::period($dateFrom, $dateTo);
        $current = $this->kpis($from, $to, $idShop);

        $result = [
            'period' => ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10), 'days' => $days],
            'currency' => $this->currency($idShop),
            'definitions' => 'Valid orders only (status flagged as validated). revenue = total paid by customers, shipping included, '
                . 'discounts deducted. products_tax_excl = products only, before discounts.',
            'kpis' => $current,
        ];

        if ($compare) {
            $previousTo = (new \DateTimeImmutable($from))->modify('-1 second');
            $previousFrom = $previousTo->modify(sprintf('-%d days', $days - 1))->format('Y-m-d 00:00:00');
            $previous = $this->kpis($previousFrom, $previousTo->format('Y-m-d H:i:s'), $idShop);

            $evolution = [];
            foreach ($current as $key => $value) {
                $before = (float) $previous[$key];
                $evolution[$key] = 0.0 === $before ? null : round(((float) $value - $before) / $before * 100, 1);
            }

            $result['previous_period'] = [
                'from' => substr($previousFrom, 0, 10),
                'to' => $previousTo->format('Y-m-d'),
                'kpis' => $previous,
            ];
            $result['evolution_percent'] = $evolution;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function timeseries(?string $dateFrom, ?string $dateTo, string $granularity, int $idShop): array
    {
        [$from, $to, $days] = self::period($dateFrom, $dateTo);
        if ('day' === $granularity && $days > 366) {
            throw new InvalidArgumentsException('Use granularity "week" or "month" for periods longer than 366 days.');
        }

        $rows = [];
        foreach ($this->stats->timeseries($from, $to, $idShop, $granularity) as $row) {
            $orders = (int) $row['orders'];
            $revenue = (float) $row['revenue_tax_excl'];
            $rows[(string) $row['period']] = [
                'period' => (string) $row['period'],
                'orders' => $orders,
                'revenue_tax_excl' => Money::round($revenue),
                'revenue_tax_incl' => Money::round($row['revenue_tax_incl']),
                'average_order_tax_excl' => $orders > 0 ? Money::round($revenue / $orders) : 0.0,
                'customers' => (int) $row['customers'],
            ];
        }

        // Fill the gaps so that periods without orders appear with zeros.
        if ('week' !== $granularity) {
            $step = 'month' === $granularity ? '+1 month' : '+1 day';
            $format = 'month' === $granularity ? 'Y-m' : 'Y-m-d';
            $cursor = new \DateTimeImmutable('month' === $granularity ? substr($from, 0, 7) . '-01' : substr($from, 0, 10));
            $end = new \DateTimeImmutable(substr($to, 0, 10));
            $filled = [];
            while ($cursor <= $end) {
                $key = $cursor->format($format);
                $filled[$key] = $rows[$key] ?? [
                    'period' => $key,
                    'orders' => 0,
                    'revenue_tax_excl' => 0.0,
                    'revenue_tax_incl' => 0.0,
                    'average_order_tax_excl' => 0.0,
                    'customers' => 0,
                ];
                $cursor = $cursor->modify($step);
            }
            $rows = $filled;
        }

        return [
            'period' => ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10)],
            'granularity' => $granularity,
            'currency' => $this->currency($idShop),
            'series' => array_values($rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function topProducts(?string $dateFrom, ?string $dateTo, string $orderBy, int $limit, int $idShop, int $idLang): array
    {
        [$from, $to] = self::period($dateFrom, $dateTo);

        return [
            'period' => ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10)],
            'currency' => $this->currency($idShop),
            'order_by' => $orderBy,
            'products' => array_map(static fn (array $row): array => [
                'id_product' => (int) $row['product_id'],
                'name' => (string) $row['name'],
                'reference' => (string) $row['reference'],
                'quantity' => (int) $row['quantity'],
                'orders' => (int) $row['orders'],
                'revenue_tax_excl' => Money::round($row['revenue_tax_excl']),
            ], $this->stats->topProducts($from, $to, $idShop, $idLang, $orderBy, $limit)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function topCategories(?string $dateFrom, ?string $dateTo, int $limit, int $idShop, int $idLang): array
    {
        [$from, $to] = self::period($dateFrom, $dateTo);

        return [
            'period' => ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10)],
            'currency' => $this->currency($idShop),
            'note' => 'Sales are attributed to the product default category.',
            'categories' => array_map(static fn (array $row): array => [
                'id_category' => (int) $row['id_category'],
                'name' => (string) $row['name'],
                'quantity' => (int) $row['quantity'],
                'orders' => (int) $row['orders'],
                'revenue_tax_excl' => Money::round($row['revenue_tax_excl']),
            ], $this->stats->topCategories($from, $to, $idShop, $idLang, $limit)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function topCustomers(?string $dateFrom, ?string $dateTo, int $limit, int $idShop, bool $revealPersonalData, bool $canReadCustomers = true): array
    {
        [$from, $to] = self::period($dateFrom, $dateTo);

        return [
            'period' => ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10)],
            'currency' => $this->currency($idShop),
            'personal_data_masked' => !$revealPersonalData,
            'customers' => array_map(static fn (array $row): array => [
                'id_customer' => (int) $row['id_customer'],
                'name' => $canReadCustomers ? PersonalDataMasker::fullName((string) $row['firstname'], (string) $row['lastname'], $revealPersonalData) : null,
                'email' => !$canReadCustomers ? null : ($revealPersonalData ? (string) $row['email'] : PersonalDataMasker::email((string) $row['email'])),
                'company' => $canReadCustomers ? (string) $row['company'] : null,
                'orders' => (int) $row['orders'],
                'revenue_tax_excl' => Money::round($row['revenue_tax_excl']),
            ], $this->stats->topCustomers($from, $to, $idShop, $limit)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function breakdown(string $dimension, ?string $dateFrom, ?string $dateTo, int $idShop, int $idLang): array
    {
        [$from, $to] = self::period($dateFrom, $dateTo);

        return [
            'period' => ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10)],
            'dimension' => $dimension,
            'currency' => $this->currency($idShop),
            'note' => 'order_state counts every order placed in the period; the other dimensions only valid orders.',
            'rows' => array_map(static function (array $row): array {
                $result = [
                    'label' => (string) ($row['label'] ?? ''),
                    'id' => null === $row['id'] ? null : (int) $row['id'],
                    'orders' => (int) $row['orders'],
                    'revenue_tax_excl' => Money::round($row['revenue_tax_excl']),
                ];
                if (isset($row['discount_tax_excl'])) {
                    $result['discount_tax_excl'] = Money::round($row['discount_tax_excl']);
                }

                return $result;
            }, $this->stats->breakdown($dimension, $from, $to, $idShop, $idLang)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function catalog(int $lowStockThreshold, int $idShop): array
    {
        $counts = $this->stats->catalogCounts($idShop, $lowStockThreshold);

        return [
            'currency' => $this->currency($idShop),
            'low_stock_threshold' => $lowStockThreshold,
            'products' => (int) ($counts['products'] ?? 0),
            'active_products' => (int) ($counts['active_products'] ?? 0),
            'inactive_products' => (int) ($counts['inactive_products'] ?? 0),
            'active_out_of_stock' => (int) ($counts['active_out_of_stock'] ?? 0),
            'active_low_stock' => (int) ($counts['active_low_stock'] ?? 0),
            'units_in_stock' => (int) ($counts['units_in_stock'] ?? 0),
            'stock_value_at_cost_price' => Money::round($counts['stock_value_wholesale'] ?? 0),
            'active_categories' => (int) ($counts['active_categories'] ?? 0),
            'note' => 'Stock figures cover products without combinations and the product-level stock of products with combinations.',
        ];
    }

    /**
     * @return array<string, int|float>
     */
    private function kpis(string $from, string $to, int $idShop): array
    {
        $totals = $this->stats->salesTotals($from, $to, $idShop);
        $orders = (int) ($totals['orders'] ?? 0);
        $revenue = (float) ($totals['revenue_tax_excl'] ?? 0);

        return [
            'valid_orders' => $orders,
            'all_orders' => $this->stats->allOrdersCount($from, $to, $idShop),
            'revenue_tax_excl' => Money::round($revenue),
            'revenue_tax_incl' => Money::round($totals['revenue_tax_incl'] ?? 0),
            'products_tax_excl' => Money::round($totals['products_tax_excl'] ?? 0),
            'shipping_tax_excl' => Money::round($totals['shipping_tax_excl'] ?? 0),
            'discounts_tax_excl' => Money::round($totals['discounts_tax_excl'] ?? 0),
            'average_order_tax_excl' => $orders > 0 ? Money::round($revenue / $orders) : 0.0,
            'units_sold' => $this->stats->unitsSold($from, $to, $idShop),
            'buying_customers' => (int) ($totals['customers'] ?? 0),
            'first_time_buyers' => $this->stats->firstTimeBuyers($from, $to, $idShop),
            'new_accounts' => $this->stats->newAccounts($from, $to, $idShop),
        ];
    }

    private function currency(int $idShop): string
    {
        return (string) \Currency::getIsoCodeById((int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop));
    }
}
