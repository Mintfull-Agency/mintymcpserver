<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Reads customer groups of a shop (Shop Parameters > Customer Settings > Groups).
 */
class CustomerGroupRepository extends SqlReader
{
    /**
     * @param string $customerScope SQL restriction on the customers counted (alias c), from customerScope()
     *
     * @return list<array{id_group: int, name: string, reduction: float, price_display_method: string, show_prices: bool, members_count: int, date_add: string}>
     */
    public function groups(int $idShop, int $idLang, ?string $query, string $customerScope): array
    {
        $rows = $this->rows(
            'SELECT g.`id_group`, gl.`name`, g.`reduction`, g.`price_display_method`, g.`show_prices`, g.`date_add`,'
            . ' (SELECT COUNT(*) FROM ' . self::table('customer_group') . ' cg INNER JOIN ' . self::table('customer') . ' c'
            . ' ON c.`id_customer` = cg.`id_customer` AND c.`deleted` = 0' . $customerScope . ' WHERE cg.`id_group` = g.`id_group`) AS members_count'
            . ' FROM ' . self::table('group') . ' g'
            . ' INNER JOIN ' . self::table('group_shop') . ' gs ON gs.`id_group` = g.`id_group` AND gs.`id_shop` = ' . $idShop
            . ' LEFT JOIN ' . self::table('group_lang') . ' gl ON gl.`id_group` = g.`id_group` AND gl.`id_lang` = ' . $idLang
            . (null === $query || '' === trim($query) ? '' : ' WHERE gl.`name` LIKE ' . self::contains($query))
            . ' ORDER BY g.`id_group`'
        );

        return array_map(static fn (array $row): array => [
            'id_group' => (int) $row['id_group'],
            'name' => (string) $row['name'],
            'reduction' => (float) $row['reduction'],
            'price_display_method' => 1 === (int) $row['price_display_method'] ? 'tax_excluded' : 'tax_included',
            'show_prices' => (bool) $row['show_prices'],
            'members_count' => (int) $row['members_count'],
            'date_add' => (string) $row['date_add'],
        ], $rows);
    }

    /**
     * The customers the shop sees: those of its shop group when the group shares customers.
     */
    public static function customerScope(int $idShop, int $idShopGroup, bool $sharesCustomers): string
    {
        return $sharesCustomers ? ' AND c.`id_shop_group` = ' . $idShopGroup : ' AND c.`id_shop` = ' . $idShop;
    }
}
