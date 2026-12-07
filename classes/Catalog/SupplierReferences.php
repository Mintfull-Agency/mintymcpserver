<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

/**
 * The suppliers of one product with the reference each one gives it (product_supplier), at the product
 * level and per combination: the source an agent copies into the MPN, or matches a supplier price list on.
 */
final class SupplierReferences
{
    /**
     * Groups at most $maxRows rows, read with a limit of $maxRows + 1 so that a cut list is told apart from a full one.
     *
     * @param list<array<string, mixed>> $rows product_supplier rows, default supplier first (see group())
     * @param int $defaultSupplierId the product's default supplier (product.id_supplier), 0 for none
     *
     * @return array{suppliers: list<array{id_supplier: int, name: string, default: bool, reference: string, combinations: list<array{id_product_attribute: int, reference: string}>}>, truncated: bool}
     */
    public static function limited(array $rows, int $defaultSupplierId, int $maxRows): array
    {
        $truncated = count($rows) > $maxRows;

        return [
            'suppliers' => self::group($truncated ? array_slice($rows, 0, $maxRows) : $rows, $defaultSupplierId),
            'truncated' => $truncated,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows product_supplier rows: id_supplier, name, id_product_attribute, product_supplier_reference
     * @param int $defaultSupplierId the product's default supplier (product.id_supplier), 0 for none
     *
     * @return list<array{id_supplier: int, name: string, default: bool, reference: string, combinations: list<array{id_product_attribute: int, reference: string}>}>
     */
    public static function group(array $rows, int $defaultSupplierId): array
    {
        $suppliers = [];
        foreach ($rows as $row) {
            $idSupplier = (int) ($row['id_supplier'] ?? 0);
            if ($idSupplier <= 0) {
                continue;
            }
            $suppliers[$idSupplier] ??= [
                'id_supplier' => $idSupplier,
                'name' => (string) ($row['name'] ?? ''),
                'default' => $idSupplier === $defaultSupplierId,
                'reference' => '',
                'combinations' => [],
            ];
            $reference = trim((string) ($row['product_supplier_reference'] ?? ''));
            $idProductAttribute = (int) ($row['id_product_attribute'] ?? 0);
            if (0 === $idProductAttribute) {
                $suppliers[$idSupplier]['reference'] = $reference;
            } elseif ('' !== $reference) {
                $suppliers[$idSupplier]['combinations'][] = ['id_product_attribute' => $idProductAttribute, 'reference' => $reference];
            }
        }
        // The default supplier first, then by id: the order the back office shows.
        usort($suppliers, static fn (array $a, array $b): int => [$b['default'], $a['id_supplier']] <=> [$a['default'], $b['id_supplier']]);

        return $suppliers;
    }
}
