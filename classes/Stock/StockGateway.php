<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Stock;

use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PrestaShop\PrestaShop\Adapter\StockManager;
use PrestaShop\PrestaShop\Adapter\SymfonyContainer;

/**
 * The core calls behind a stock change, kept apart so the rules around them can be tested.
 *
 * It follows the Catalog > Stock page (StockRepository::updateStock() of the core): the change goes
 * through StockAvailable::updateQuantity() with the "employee edition" reason, so packs, the
 * actionUpdateQuantity hook and the low stock e-mail behave as in the back office. The physical and
 * reserved quantities of the product are then brought in line, as that page does.
 *
 * The core saves the stock movement through a Symfony service, and silently skips it when no Symfony
 * container is booted, which is the case of the MCP endpoint (a front controller): the quantity would
 * change with no trace in the Movements tab. Without that container, the movement is saved here
 * through the StockMvt object model, with the same values as the core.
 *
 * While a tool call is recorded in the history, the line moved on purpose is named to it first: the
 * other stock lines the core writes in the same call (total of the combinations, pack items) moved
 * because of it, and are moved back with it by an undo (ChangeRecording::stockWillMove()).
 */
class StockGateway
{
    public const MOVEMENT_REPOSITORY = 'prestashop.core.api.stock_movement.repository';

    public function __construct(private readonly ?ModuleLogger $logger = null)
    {
    }

    public function defaultPackStockType(): int
    {
        return (int) \Configuration::get('PS_PACK_STOCK_TYPE');
    }

    /**
     * @return bool whether the stock movement was saved
     */
    public function applyDelta(int $idProduct, int $idCombination, int $delta, int $idShop, \Employee $employee): bool
    {
        $reason = (int) \Configuration::get($delta > 0 ? 'PS_STOCK_MVT_INC_EMPLOYEE_EDITION' : 'PS_STOCK_MVT_DEC_EMPLOYEE_EDITION');
        $coreSavesMovement = $this->coreSavesMovements();

        ChangeCapture::active()?->stockWillMove($idProduct, $idCombination, $idShop);
        $done = $this->updateQuantity($idProduct, $idCombination, $delta, $idShop, $coreSavesMovement, [
            'id_stock_mvt_reason' => $reason,
            'id_shop' => $idShop,
        ]);
        if (!$done) {
            throw new ToolException(
                sprintf('PrestaShop refused to change the stock of product %d.', $idProduct),
                'Check the product in Catalog > Products, then try again.'
            );
        }

        $this->syncPhysicalQuantity($idProduct, $idShop);

        return $coreSavesMovement || $this->saveMovement($idProduct, $idCombination, $delta, $idShop, $reason, $employee);
    }

    /**
     * Whether StockAvailable::updateQuantity() can save the movement itself (it needs the Symfony container).
     */
    /**
     * Sets the quantity of one stock line, as the product page does when a product joins a shop
     * (ProductStockUpdater): that line only, never the products of a pack nor the packs that contain
     * the product, which StockAvailable::updateQuantity() moves with it.
     *
     * @return bool whether the stock movement was saved
     */
    public function setLineQuantity(int $idProduct, int $idCombination, int $quantity, int $idShop, \Employee $employee): bool
    {
        $delta = $quantity - $this->lineQuantity($idProduct, $idCombination, $idShop);
        if (0 === $delta) {
            return true;
        }
        ChangeCapture::active()?->stockWillMove($idProduct, $idCombination, $idShop);
        $this->writeLineQuantity($idProduct, $idCombination, $quantity, $idShop);
        $this->syncPhysicalQuantity($idProduct, $idShop);
        $reason = (int) \Configuration::get($delta > 0 ? 'PS_STOCK_MVT_INC_EMPLOYEE_EDITION' : 'PS_STOCK_MVT_DEC_EMPLOYEE_EDITION');

        return $this->saveMovement($idProduct, $idCombination, $delta, $idShop, $reason, $employee);
    }

    protected function lineQuantity(int $idProduct, int $idCombination, int $idShop): int
    {
        return (int) \StockAvailable::getQuantityAvailableByProduct($idProduct, $idCombination, $idShop);
    }

    /**
     * The line only, and the total line of the product's combinations (StockAvailable::postSave()).
     */
    protected function writeLineQuantity(int $idProduct, int $idCombination, int $quantity, int $idShop): void
    {
        \StockAvailable::setQuantity($idProduct, $idCombination, $quantity, $idShop, false);
    }

    protected function coreSavesMovements(): bool
    {
        $container = SymfonyContainer::getInstance();

        return null !== $container && $container->has(self::MOVEMENT_REPOSITORY);
    }

    /**
     * @param array<string, int> $params
     */
    protected function updateQuantity(int $idProduct, int $idCombination, int $delta, int $idShop, bool $addMovement, array $params): bool
    {
        return false !== \StockAvailable::updateQuantity($idProduct, $idCombination, $delta, $idShop, $addMovement, $params);
    }

    protected function syncPhysicalQuantity(int $idProduct, int $idShop): void
    {
        (new StockManager())->updatePhysicalProductQuantity(
            $idShop,
            (int) \Configuration::get('PS_OS_ERROR'),
            (int) \Configuration::get('PS_OS_CANCELED'),
            $idProduct
        );
    }

    protected function stockId(int $idProduct, int $idCombination, int $idShop): int
    {
        return (int) \StockAvailable::getStockAvailableIdByProductId($idProduct, $idCombination, $idShop);
    }

    protected function addMovement(\StockMvt $movement): bool
    {
        return (bool) $movement->add();
    }

    /**
     * The movement StockManager::prepareMovement() of the core builds, saved through the object model.
     */
    private function saveMovement(int $idProduct, int $idCombination, int $delta, int $idShop, int $reason, \Employee $employee): bool
    {
        $context = ['id_product' => $idProduct, 'id_product_attribute' => $idCombination, 'id_shop' => $idShop, 'delta' => $delta];

        $idStock = $this->stockId($idProduct, $idCombination, $idShop);
        if ($idStock <= 0) {
            $this->logger?->error('Stock changed through MCP but its stock line was not found to save the movement', $context);

            return false;
        }

        $movement = new \StockMvt();
        $movement->id_stock = $idStock;
        $movement->id_stock_mvt_reason = $reason;
        $movement->sign = $delta > 0 ? 1 : -1;
        $movement->physical_quantity = abs($delta);
        $movement->price_te = 0.0;
        $movement->date_add = date('Y-m-d H:i:s');
        $movement->id_employee = (int) $employee->id;
        $movement->employee_firstname = (string) $employee->firstname;
        $movement->employee_lastname = (string) $employee->lastname;

        try {
            return $this->addMovement($movement);
        } catch (\PrestaShopException $e) {
            $this->logger?->error('Stock changed through MCP but its movement could not be saved: ' . $e->getMessage(), $context);

            return false;
        }
    }
}
