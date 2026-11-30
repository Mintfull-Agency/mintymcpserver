<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

/**
 * Carriers of the token's shop as Shipping > Carriers lists them.
 */
class CarrierLister
{
    private const SHIPPING_METHODS = [0 => 'default', 1 => 'weight', 2 => 'price', 3 => 'free'];

    public function __construct(private readonly CarrierRepository $repository)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function list(int $idShop, int $idLang, ?bool $active): array
    {
        $rows = $this->repository->carriers($idShop, $idLang, $active);
        $ids = array_map(static fn (array $row): int => (int) $row['id_carrier'], $rows);
        $zones = $this->repository->zones($ids);
        $shops = $this->repository->shops($ids);
        $shopName = (string) \Configuration::get('PS_SHOP_NAME', null, null, $idShop);

        return [
            'count' => count($rows),
            'carriers' => array_map(static fn (array $row): array => [
                'id_carrier' => (int) $row['id_carrier'],
                'id_reference' => (int) $row['id_reference'],
                // The core stores the shop's own pickup carrier as "0" and shows the shop name.
                'name' => '0' === (string) $row['name'] ? $shopName : (string) $row['name'],
                'delay' => (string) $row['delay'],
                'active' => (bool) $row['active'],
                'is_free' => (bool) $row['is_free'],
                'shipping_method' => self::SHIPPING_METHODS[(int) $row['shipping_method']] ?? 'default',
                'out_of_range' => 1 === (int) $row['range_behavior'] ? 'disabled' : 'highest_range',
                'handling_fees' => (bool) $row['shipping_handling'],
                'max_weight' => round((float) $row['max_weight'], 3),
                'grade' => (int) $row['grade'],
                'tracking_url' => (string) $row['url'],
                'module' => (bool) $row['is_module'] && '' !== (string) $row['external_module_name'] ? (string) $row['external_module_name'] : null,
                'zones' => $zones[(int) $row['id_carrier']] ?? [],
                'shops' => $shops[(int) $row['id_carrier']] ?? [],
            ], $rows),
            'note' => 'An edited carrier gets a new id_carrier; id_reference stays the same. Orders keep the id_carrier they were placed with.',
        ];
    }
}
