<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Stock;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\ShopAuthority;

/**
 * Sets the available quantity of a product or a combination, as Catalog > Stock does.
 *
 * Stock shared by a shop group is one quantity for every shop of the group: changing it from one shop
 * changes it everywhere, so it needs all_shops and an employee allowed on each of those shops.
 */
class StockWriter
{
    public const MAX_QUANTITY = 999999999;

    // Pack::STOCK_TYPE_* of the core.
    private const PACK_PRODUCTS_ONLY = 1;
    private const PACK_BOTH = 2;
    private const PACK_DEFAULT = 3;

    public function __construct(
        private readonly StockRepository $stock,
        private readonly StockService $reader,
        private readonly StockGateway $gateway,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function setQuantity(
        int $idProduct,
        ?int $idCombination,
        ?int $quantity,
        ?int $delta,
        bool $allShops,
        bool $dryRun,
        \Employee $employee,
        int $idShop,
        int $idLang,
    ): array {
        if ((null === $quantity) === (null === $delta)) {
            throw new InvalidArgumentsException(
                'Give either quantity (the new quantity) or delta (a movement), not both nor neither.',
                null,
                ['quantity' => 'one of quantity or delta', 'delta' => 'one of quantity or delta']
            );
        }

        $product = $this->stock->product($idProduct, $idShop, $idLang);
        if (null === $product) {
            throw StockService::productNotFound($idProduct);
        }

        $combinationIds = array_map(
            static fn (array $row): int => (int) $row['id_product_attribute'],
            $this->stock->combinations($idProduct, $idShop)
        );
        if (null === $idCombination && [] !== $combinationIds) {
            throw new InvalidArgumentsException(
                sprintf('Product %d has combinations: its quantity is the total of theirs.', $idProduct),
                'Give the combination_id to change (see stock_get).',
                ['combination_id' => 'required for a product with combinations']
            );
        }
        if (null !== $idCombination && !in_array($idCombination, $combinationIds, true)) {
            throw new NotFoundException(
                sprintf('Combination %d is not one of product %d on this shop.', $idCombination, $idProduct),
                'List the combinations of the product with stock_get.'
            );
        }
        $idCombination ??= 0;

        $packMovesItems = false;
        if ((bool) $product['cache_is_pack']) {
            $packType = (int) $product['pack_stock_type'];
            if (self::PACK_DEFAULT === $packType) {
                $packType = $this->gateway->defaultPackStockType();
            }
            if (self::PACK_PRODUCTS_ONLY === $packType) {
                throw new ConflictException(
                    sprintf('Pack %d takes its quantity from the products it holds: it has no stock of its own to set.', $idProduct),
                    'Change the stock of the products of the pack instead.'
                );
            }
            $packMovesItems = self::PACK_BOTH === $packType;
        }

        $rows = $this->stock->stockRows($idProduct, $idShop);
        $previous = (int) ($rows[$idCombination]['quantity'] ?? 0);
        $delta ??= (int) $quantity - $previous;
        $target = $previous + $delta;
        if (abs($target) > self::MAX_QUANTITY) {
            throw new InvalidArgumentsException(sprintf('The resulting quantity %d is out of range.', $target));
        }

        $stockShops = $this->stock->stockShopIds($idShop);
        $otherShops = $this->reader->otherShops($idShop);
        if ([] !== $otherShops) {
            ShopAuthority::assertManagesAll($stockShops, $employee, 'stock');
        }

        $result = [
            'product_id' => $idProduct,
            'combination_id' => $idCombination,
            'name' => (string) $product['name'],
            'previous_quantity' => $previous,
            'delta' => $delta,
            'quantity' => $target,
        ];
        if ([] !== $otherShops) {
            $result['stock_shared_with_shops'] = $otherShops;
        }
        if ($packMovesItems && 0 !== $delta) {
            $result['note'] = 'This pack counts its own stock and the stock of its products: they move by the same amount times their quantity in the pack.';
        }

        if (0 === $delta) {
            return ['changed' => false, 'dry_run' => $dryRun] + $result;
        }

        if ($dryRun) {
            return [
                'dry_run' => true,
                'changed' => false,
                'would_change' => true,
                'all_shops_required' => [] !== $otherShops && !$allShops,
            ] + $result;
        }

        if ([] !== $otherShops && !$allShops) {
            throw new ConflictException(
                sprintf(
                    'The stock of product %d is shared with %s: changing it here changes it there too.',
                    $idProduct,
                    implode(', ', array_map(static fn (array $shop): string => sprintf('%s (%d)', $shop['name'], $shop['id']), $otherShops))
                ),
                'Tell the user which shops share this stock, then call again with all_shops true once they agree.'
            );
        }

        $movementSaved = $this->gateway->applyDelta($idProduct, $idCombination, $delta, $idShop, $employee);
        $after = $this->stock->stockRows($idProduct, $idShop);
        $result['quantity'] = (int) ($after[$idCombination]['quantity'] ?? $target);
        $result['movement_saved'] = $movementSaved;
        if (!$movementSaved) {
            // The quantity did change: saying the call failed would invite a second, doubled movement.
            $result['warning'] = 'The quantity was changed but its stock movement could not be saved: it will not appear in the Movements tab of Catalog > Stock. The shop administrator will find the cause in Advanced Parameters > Logs.';
        }

        $this->logger->info('Stock quantity changed through MCP', [
            'id_product' => $idProduct,
            'id_product_attribute' => $idCombination,
            'id_shop' => $idShop,
            'delta' => $delta,
            'id_employee' => (int) $employee->id,
        ]);

        return ['changed' => true, 'dry_run' => false] + $result;
    }
}
