<?php

declare(strict_types=1);

namespace MintyMcpExample;

/**
 * Read side: the valid orders of the day on one shop.
 */
class OrderCounter
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @return array{orders: int, revenue_tax_excl: float}
     */
    public function today(int $idShop): array
    {
        $query = new \DbQuery();
        $query->select('COUNT(*) AS orders, COALESCE(SUM(o.total_paid_tax_excl / o.conversion_rate), 0) AS revenue');
        $query->from('orders', 'o');
        $query->where('o.id_shop = ' . (int) $idShop);
        $query->where('o.valid = 1');
        $query->where('o.date_add >= \'' . pSQL(date('Y-m-d 00:00:00')) . '\'');

        $row = $this->db->getRow($query);

        return [
            'orders' => (int) ($row['orders'] ?? 0),
            'revenue_tax_excl' => round((float) ($row['revenue'] ?? 0), 2),
        ];
    }
}
