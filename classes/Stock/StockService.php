<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Stock;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;

/**
 * Stock reads: one product per combination, what runs low, and the movement history.
 */
class StockService
{
    private const OUT_OF_STOCK = [0 => 'deny_orders', 1 => 'allow_orders', 2 => 'shop_default'];

    public function __construct(private readonly StockRepository $stock)
    {
    }

    /**
     * Quantities of one product, per combination when it has some.
     *
     * @return array<string, mixed>
     */
    public function productStock(int $idProduct, int $idShop, int $idLang): array
    {
        $product = $this->stock->product($idProduct, $idShop, $idLang);
        if (null === $product) {
            throw self::productNotFound($idProduct);
        }

        $rows = $this->stock->stockRows($idProduct, $idShop);
        $combinations = $this->stock->combinations($idProduct, $idShop);
        $labels = $this->stock->attributeLabels(
            array_map(static fn (array $row): int => (int) $row['id_product_attribute'], $combinations),
            $idLang
        );

        $productLine = self::quantities($rows[0] ?? []);
        $productThreshold = self::threshold($product['low_stock_threshold'] ?? null);

        $result = [
            'product_id' => $idProduct,
            'name' => (string) $product['name'],
            'reference' => (string) $product['reference'],
            'active' => (bool) $product['active'],
            'supplier' => (int) $product['id_supplier'] > 0
                ? ['id' => (int) $product['id_supplier'], 'name' => (string) $product['supplier']]
                : null,
            'is_pack' => (bool) $product['cache_is_pack'],
            'has_combinations' => [] !== $combinations,
        ] + $productLine + [
            'low_stock_threshold' => $productThreshold,
            'low_stock_alert' => (bool) $product['low_stock_alert'],
        ];

        if ([] === $combinations) {
            $result['below_threshold'] = null === $productThreshold ? null : $productLine['quantity'] <= $productThreshold;
        } else {
            $result['combinations'] = array_map(static function (array $combination) use ($rows, $labels): array {
                $id = (int) $combination['id_product_attribute'];
                $line = self::quantities($rows[$id] ?? []);
                $threshold = self::threshold($combination['low_stock_threshold'] ?? null);

                return [
                    'combination_id' => $id,
                    'attributes' => $labels[$id] ?? '',
                    'reference' => (string) $combination['reference'],
                    'default' => (bool) $combination['default_on'],
                ] + $line + [
                    'low_stock_threshold' => $threshold,
                    'below_threshold' => null === $threshold ? null : $line['quantity'] <= $threshold,
                    'low_stock_alert' => (bool) $combination['low_stock_alert'],
                ];
            }, $combinations);
        }

        $sharedWith = $this->otherShops($idShop);
        if ([] !== $sharedWith) {
            $result['stock_shared_with_shops'] = $sharedWith;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function lowStock(?int $threshold, bool $includeInactive, ?int $idCategory, ?int $idSupplier, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $found = $this->stock->lowStock($threshold, $includeInactive, $idCategory, $idSupplier, $idShop, $idLang, $limit, $offset);
        $combinationIds = array_values(array_filter(array_map(
            static fn (array $row): int => (int) $row['id_product_attribute'],
            $found['rows']
        )));
        $labels = $this->stock->attributeLabels($combinationIds, $idLang);

        return [
            'threshold' => null === $threshold ? 'own low stock level of each product or combination (0 when none is set)' : $threshold,
            'items' => array_map(static fn (array $row): array => [
                'product_id' => (int) $row['id_product'],
                'combination_id' => (int) $row['id_product_attribute'],
                'name' => (string) $row['name'],
                'attributes' => $labels[(int) $row['id_product_attribute']] ?? '',
                'reference' => (string) $row['reference'],
                'quantity' => (int) $row['quantity'],
                'threshold_used' => (int) $row['threshold_used'],
                'own_low_stock_threshold' => self::threshold($row['own_threshold'] ?? null),
                'active' => (bool) $row['active'],
                'supplier' => null === $row['supplier'] ? null : (string) $row['supplier'],
            ], $found['rows']),
            'returned' => count($found['rows']),
            'total_count' => $found['total'],
            'offset' => $offset,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function movements(MovementFilter $filter, int $idShop, int $idLang, int $limit, int $offset): array
    {
        if (null !== $filter->idCombination && null === $filter->idProduct) {
            throw new InvalidArgumentsException('combination_id needs product_id.', 'Give the product_id the combination belongs to (see stock_get).');
        }
        if (null !== $filter->from && null !== $filter->to && $filter->from > $filter->to) {
            throw new InvalidArgumentsException('date_from must be before or equal to date_to.');
        }

        $found = $this->stock->movements($filter, $idShop, $idLang, $limit, $offset);
        $combinationIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) $row['id_product_attribute'],
            $found['rows']
        ))));
        $labels = $this->stock->attributeLabels($combinationIds, $idLang);

        return [
            'movements' => array_map(static fn (array $row): array => [
                'movement_id' => (int) $row['id_stock_mvt'],
                'date' => (string) $row['date_add'],
                'product_id' => (int) $row['id_product'],
                'combination_id' => (int) $row['id_product_attribute'],
                'name' => (string) $row['name'],
                'attributes' => $labels[(int) $row['id_product_attribute']] ?? '',
                'reference' => (string) $row['reference'],
                'quantity' => ((int) $row['sign'] < 0 ? -1 : 1) * (int) $row['physical_quantity'],
                'reason_id' => (int) $row['id_stock_mvt_reason'],
                'reason' => (string) $row['reason'],
                'order_id' => (int) $row['id_order'] > 0 ? (int) $row['id_order'] : null,
                'employee_id' => (int) $row['id_employee'] > 0 ? (int) $row['id_employee'] : null,
                'employee' => trim((string) $row['employee_firstname'] . ' ' . (string) $row['employee_lastname']),
            ], $found['rows']),
            'returned' => count($found['rows']),
            'total_count' => $found['total'],
            'offset' => $offset,
            'reasons' => array_map(static fn (array $row): array => [
                'reason_id' => (int) $row['id_stock_mvt_reason'],
                'name' => (string) $row['name'],
                'sign' => (int) $row['sign'] < 0 ? -1 : 1,
            ], $this->stock->movementReasons($idLang)),
        ];
    }

    /**
     * Other shops selling from the stock of this one.
     *
     * @return list<array{id: int, name: string}>
     */
    public function otherShops(int $idShop): array
    {
        $others = array_values(array_filter(
            $this->stock->stockShopIds($idShop),
            static fn (int $id): bool => $id !== $idShop
        ));
        $names = $this->stock->shopNames($others);

        return array_map(static fn (int $id): array => ['id' => $id, 'name' => $names[$id] ?? ''], $others);
    }

    public static function productNotFound(int $idProduct): NotFoundException
    {
        return new NotFoundException(
            sprintf('Product %d does not exist on this shop.', $idProduct),
            'Find the product id with products_search.'
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{quantity: int, physical_quantity: int, reserved_quantity: int, location: string, when_out_of_stock: string}
     */
    private static function quantities(array $row): array
    {
        return [
            'quantity' => (int) ($row['quantity'] ?? 0),
            'physical_quantity' => (int) ($row['physical_quantity'] ?? 0),
            'reserved_quantity' => (int) ($row['reserved_quantity'] ?? 0),
            'location' => (string) ($row['location'] ?? ''),
            'when_out_of_stock' => self::OUT_OF_STOCK[(int) ($row['out_of_stock'] ?? 2)] ?? 'shop_default',
        ];
    }

    private static function threshold(mixed $value): ?int
    {
        return null === $value || '' === $value ? null : (int) $value;
    }
}
