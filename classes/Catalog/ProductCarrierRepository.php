<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Configuration;
use Db;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;

/**
 * The carriers ticked on products (product page > Shipping > Carriers): table product_carrier, one
 * row per product, carrier reference and shop.
 *
 * Carriers are named by their id_reference there: editing a carrier in the back office creates a
 * new id_carrier and marks the old one deleted, with the same reference. The core reads the rows
 * through the carriers still there (Product::getCarriers(), deleted = 0): a row whose carriers are
 * all deleted counts as not ticked, here too.
 *
 * The core's own writer (SetCarriersCommand) runs on the Symfony command bus, which the MCP endpoint
 * (a front controller) does not boot: the same rows are written here, by SQL on integers only.
 * Additions are written before removals, so that a write stopped half-way never leaves a product
 * with no carrier ticked (which would open it to every carrier).
 *
 * Every read is on the master: a bulk change reads what its next statements write, and the history
 * reads it again right after them.
 */
class ProductCarrierRepository
{
    private const CHUNK = 200;

    /**
     * Carriers of the shop as Shipping > Carriers lists them (deleted versions excluded): on_shop is
     * always true.
     *
     * @return list<array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}>
     */
    public function shopCarriers(int $idShop): array
    {
        return $this->carrierRows(
            'SELECT c.id_carrier, c.id_reference, c.name, c.active, 1 AS on_shop FROM `' . _DB_PREFIX_ . 'carrier` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'carrier_shop` cs ON (cs.id_carrier = c.id_carrier AND cs.id_shop = ' . $idShop . ')'
            . ' WHERE c.deleted = 0 ORDER BY c.position ASC, c.id_carrier ASC',
            $idShop
        );
    }

    /**
     * Reference of each carrier id, deleted versions included: an id read in an old order or an old
     * listing still names its carrier.
     *
     * @param list<int> $carrierIds
     *
     * @return array<int, int> id_reference by id_carrier
     */
    public function referencesOfIds(array $carrierIds): array
    {
        if ([] === $carrierIds) {
            return [];
        }
        $rows = Db::getInstance()->executeS(
            'SELECT id_carrier, id_reference FROM `' . _DB_PREFIX_ . 'carrier` WHERE id_carrier IN (' . self::in($carrierIds) . ')'
        );
        $references = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $references[(int) $row['id_carrier']] = (int) $row['id_reference'];
        }

        return $references;
    }

    /**
     * The references among these that still have a carrier (deleted = 0).
     *
     * @param list<int> $references
     *
     * @return list<int>
     */
    public function liveReferences(array $references): array
    {
        if ([] === $references) {
            return [];
        }
        $rows = Db::getInstance()->executeS(
            'SELECT DISTINCT id_reference FROM `' . _DB_PREFIX_ . 'carrier` WHERE deleted = 0 AND id_reference IN (' . self::in($references) . ')'
        );

        return array_map(static fn (array $row): int => (int) $row['id_reference'], is_array($rows) ? array_values($rows) : []);
    }

    /**
     * Current version of each reference (any shop), to name and describe what products have ticked.
     * on_shop says whether it is one of the carriers of $idShop: the core offers only those
     * (Carrier::getAvailableCarrierList()), so a product whose enabled carriers are all of other
     * shops cannot be ordered there.
     *
     * @param list<int> $references
     *
     * @return array<int, array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}> by reference
     */
    public function carriers(int $idShop, array $references): array
    {
        if ([] === $references) {
            return [];
        }
        $carriers = [];
        foreach ($this->carrierRows(
            'SELECT c.id_carrier, c.id_reference, c.name, c.active, EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'carrier_shop` cs'
            . ' WHERE cs.id_carrier = c.id_carrier AND cs.id_shop = ' . $idShop . ') AS on_shop FROM `' . _DB_PREFIX_ . 'carrier` c'
            . ' WHERE c.deleted = 0 AND c.id_reference IN (' . self::in($references) . ') ORDER BY c.position ASC, c.id_carrier ASC',
            $idShop
        ) as $carrier) {
            // Two current versions of one reference should not exist; the first one wins.
            $carriers[$carrier['id_reference']] ??= $carrier;
        }

        return $carriers;
    }

    /**
     * Carrier references ticked for each product on the shop, those of deleted carriers left out.
     *
     * @param list<int> $productIds
     *
     * @return array<int, list<int>> by product, [] when none is ticked (the product accepts every carrier)
     */
    public function references(int $idShop, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $ticked = array_fill_keys($productIds, []);
        $rows = Db::getInstance()->executeS(
            'SELECT DISTINCT pc.id_product, pc.id_carrier_reference FROM `' . _DB_PREFIX_ . 'product_carrier` pc'
            . ' WHERE pc.id_shop = ' . $idShop . ' AND pc.id_product IN (' . self::in($productIds) . ')'
            . ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'carrier` c WHERE c.id_reference = pc.id_carrier_reference AND c.deleted = 0)'
            . ' ORDER BY pc.id_product ASC, pc.id_carrier_reference ASC'
        );
        foreach (is_array($rows) ? $rows : [] as $row) {
            $ticked[(int) $row['id_product']][] = (int) $row['id_carrier_reference'];
        }

        return $ticked;
    }

    /**
     * The carriers ticked for each product on the shop, as the product descriptions show them.
     *
     * @param list<int> $productIds
     *
     * @return array<int, list<array{id: int, name: string, active: bool, on_shop: bool}>> by product, [] when none is ticked
     */
    public function ticked(int $idShop, array $productIds): array
    {
        $references = $this->references($idShop, $productIds);
        $carriers = $this->carriers($idShop, array_values(array_unique(array_merge([], ...array_values($references)))));
        $ticked = [];
        foreach ($references as $idProduct => $list) {
            $ticked[$idProduct] = [];
            foreach ($list as $reference) {
                if (isset($carriers[$reference])) {
                    $carrier = $carriers[$reference];
                    $ticked[$idProduct][] = ['id' => $carrier['id'], 'name' => $carrier['name'], 'active' => $carrier['active'], 'on_shop' => $carrier['on_shop']];
                }
            }
        }

        return $ticked;
    }

    /**
     * Ticks the carriers on the products, those already ticked are left as they are.
     *
     * @param list<int> $productIds
     * @param list<int> $references
     *
     * @throws PartialWrite naming the products already written
     */
    public function add(int $idShop, array $productIds, array $references): void
    {
        if ([] === $productIds || [] === $references) {
            return;
        }
        self::linksWillChange($productIds);
        $this->insert($idShop, $productIds, $references);
    }

    /**
     * Unticks the carriers on the products. The caller never empties a list this way: a product
     * with none ticked would accept every carrier, the removed ones included.
     *
     * @param list<int> $productIds
     * @param list<int> $references
     *
     * @throws PartialWrite when part of the products were written
     */
    public function remove(int $idShop, array $productIds, array $references): void
    {
        if ([] === $productIds || [] === $references) {
            return;
        }
        self::linksWillChange($productIds);
        $this->delete($idShop, $productIds, ' AND id_carrier_reference IN (' . self::in($references) . ')', 'The carriers were removed from products %s; the others were not changed.');
    }

    /**
     * Makes these carriers the only ones ticked on the products; [] unticks them all (the products
     * accept every carrier again).
     *
     * @param list<int> $productIds
     * @param list<int> $references
     *
     * @throws PartialWrite naming what was already written
     */
    public function set(int $idShop, array $productIds, array $references): void
    {
        if ([] === $productIds) {
            return;
        }
        self::linksWillChange($productIds);
        $this->insert($idShop, $productIds, $references);
        $others = [] === $references ? '' : ' AND id_carrier_reference NOT IN (' . self::in($references) . ')';
        $done = [] === $references
            ? 'Every carrier was unticked on products %s; the others were not changed.'
            : 'The carriers were ticked on every product, but the former ones were unticked only on products %s: the others accept both lists.';
        $this->delete($idShop, $productIds, $others, $done);
    }

    /**
     * @param list<int> $productIds
     * @param list<int> $references
     */
    private function insert(int $idShop, array $productIds, array $references): void
    {
        if ([] === $references) {
            return;
        }
        $done = [];
        try {
            foreach (array_chunk($productIds, self::CHUNK) as $chunk) {
                $rows = [];
                foreach ($chunk as $idProduct) {
                    foreach ($references as $reference) {
                        $rows[] = ['id_product' => (int) $idProduct, 'id_carrier_reference' => (int) $reference, 'id_shop' => $idShop];
                    }
                }
                if (!Db::getInstance()->insert('product_carrier', $rows, false, true, Db::INSERT_IGNORE)) {
                    throw new \RuntimeException('Insert into product_carrier failed.');
                }
                array_push($done, ...$chunk);
            }
        } catch (\Throwable $e) {
            throw new PartialWrite(sprintf('The carriers were ticked on products %s before the failure; the others were not changed.', self::list($done)), $e);
        }
    }

    /**
     * @param list<int> $productIds
     * @param string $done what was written when only part of the products were, %s = their ids
     */
    private function delete(int $idShop, array $productIds, string $condition, string $done): void
    {
        $written = [];
        try {
            foreach (array_chunk($productIds, self::CHUNK) as $chunk) {
                if (!Db::getInstance()->delete('product_carrier', 'id_shop = ' . $idShop . ' AND id_product IN (' . self::in($chunk) . ')' . $condition)) {
                    throw new \RuntimeException('Delete from product_carrier failed.');
                }
                array_push($written, ...$chunk);
            }
        } catch (\Throwable $e) {
            throw new PartialWrite(sprintf($done, self::list($written)), $e);
        }
    }

    /**
     * product_carrier is written by SQL: the history reads the carriers of each product before.
     *
     * @param list<int> $productIds
     */
    private static function linksWillChange(array $productIds): void
    {
        $recording = ChangeCapture::active();
        foreach (null === $recording ? [] : $productIds as $idProduct) {
            $recording->productLinksWillChange((int) $idProduct, ProductLinks::CARRIERS);
        }
    }

    /**
     * @return list<array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}>
     */
    private function carrierRows(string $sql, int $idShop): array
    {
        $rows = Db::getInstance()->executeS($sql);
        $shopName = null;
        $carriers = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = (string) $row['name'];
            if ('0' === $name) {
                // The core stores the shop's own pickup carrier as "0" and shows the shop name.
                $name = $shopName ??= (string) Configuration::get('PS_SHOP_NAME', null, null, $idShop);
            }
            $carriers[] = [
                'id' => (int) $row['id_carrier'],
                'id_reference' => (int) $row['id_reference'],
                'name' => $name,
                'active' => (bool) $row['active'],
                'on_shop' => (bool) $row['on_shop'],
            ];
        }

        return $carriers;
    }

    /**
     * @param list<int> $ids
     */
    private static function in(array $ids): string
    {
        return implode(',', array_map('intval', $ids));
    }

    /**
     * @param list<int> $ids
     */
    private static function list(array $ids): string
    {
        return [] === $ids ? 'none' : implode(',', $ids);
    }
}
