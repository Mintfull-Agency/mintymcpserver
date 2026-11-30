<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Stock\StockGateway;
use Mintfull\MintyMcpServer\Stock\StockRepository;

/**
 * StockLedger on the stock classes of stock_set_quantity: same reads, same gateway, same rules.
 */
final class PrestaShopStockLedger implements StockLedger
{
    public function __construct(
        private readonly StockRepository $stock,
        private readonly StockGateway $gateway,
    ) {
    }

    public function quantity(int $idProduct, int $idProductAttribute, int $idShop): ?int
    {
        if (null === $this->stock->product($idProduct, $idShop, 0)) {
            return null;
        }
        if ($idProductAttribute > 0) {
            $combinationIds = array_map(
                static fn (array $row): int => (int) $row['id_product_attribute'],
                $this->stock->combinations($idProduct, $idShop)
            );
            if (!in_array($idProductAttribute, $combinationIds, true)) {
                return null;
            }
        }

        return (int) ($this->stock->stockRows($idProduct, $idShop)[$idProductAttribute]['quantity'] ?? 0);
    }

    public function refusal(int $idProduct, int $idProductAttribute, int $idShop): ?string
    {
        // Same rule as StockWriter: a pack that takes its quantity from its products has no stock to move.
        $product = $this->stock->product($idProduct, $idShop, 0);
        if (null === $product || !(bool) $product['cache_is_pack']) {
            return null;
        }
        $type = (int) $product['pack_stock_type'];
        if (\Pack::STOCK_TYPE_DEFAULT === $type) {
            $type = $this->gateway->defaultPackStockType();
        }

        return \Pack::STOCK_TYPE_PRODUCTS_ONLY === $type ? self::PACK_WITHOUT_OWN_STOCK : null;
    }

    public function sharedWith(int $idShop): array
    {
        return array_values(array_filter($this->stock->stockShopIds($idShop), static fn (int $id): bool => $id !== $idShop));
    }

    public function mayMove(int $idShop, int $idEmployee): bool
    {
        $employee = new \Employee($idEmployee);
        if (!\Validate::isLoadedObject($employee)) {
            return false;
        }
        try {
            ShopAuthority::assertManagesAll($this->stock->stockShopIds($idShop), $employee, 'stock');
        } catch (ForbiddenException) {
            // The answer of the rule, not a failure: the preview names the reason.
            return false;
        }

        return true;
    }

    public function move(int $idProduct, int $idProductAttribute, int $delta, int $idShop, int $idEmployee): bool
    {
        $employee = new \Employee($idEmployee);
        if (!\Validate::isLoadedObject($employee)) {
            throw new \RuntimeException(sprintf('Employee %d not found: the stock movement needs its name.', $idEmployee));
        }
        ShopAuthority::assertManagesAll($this->stock->stockShopIds($idShop), $employee, 'stock');

        return $this->gateway->applyDelta($idProduct, $idProductAttribute, $delta, $idShop, $employee);
    }
}
