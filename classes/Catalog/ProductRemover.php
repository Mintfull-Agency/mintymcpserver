<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Catalog\Images\ImageRemover;
use Mintfull\MintyMcpServer\Catalog\Images\ProductImageAttacher;
use Mintfull\MintyMcpServer\CatalogStructure\AllShopsContext;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Deletes a product whole. Product::delete() stops half way when Image::delete() does (see ImageRemover):
 * the product is gone, its categories, features, suppliers... are not.
 *
 * The images are not deleted first: the core or a module may still refuse to delete the product, which
 * would then be left without its images. The core goes first, and is called again once the images that
 * stopped it are out of the way.
 */
class ProductRemover
{
    public function __construct(
        private readonly \Db $db,
        private readonly ImageRemover $images,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * Takes the product off the shop, and deletes it when no other shop has it.
     *
     * @return bool false when PrestaShop refused, the product being still there
     */
    public function remove(\Product $product, int $idShop): bool
    {
        $idProduct = (int) $product->id;
        if ($this->isOnAnotherShop($idProduct, $idShop)) {
            return (bool) $product->delete();
        }

        // In the context of the last shop only, the core keeps the images and combinations that still have
        // rows of the shops the product was taken off before.
        return AllShopsContext::run($idShop, fn (): bool => $this->deleteWhole($product, $idProduct));
    }

    private function deleteWhole(\Product $product, int $idProduct): bool
    {
        // Read now: the rows of the image that stops the core are gone afterwards, its files are not.
        $imageIds = $this->images->imagesOf($idProduct);
        try {
            $deleted = (bool) $product->delete();
        } catch (\Throwable $e) {
            if ($this->exists($idProduct)) {
                throw $e;
            }
            $this->logger->warning('The core stopped while deleting a product, the rest is deleted here: ' . $e->getMessage(), ['id_product' => $idProduct]);
            $deleted = false;
        }
        if (!$deleted) {
            if ($this->exists($idProduct)) {
                return false;
            }
            $this->images->removeImages($idProduct, $imageIds);
            if (!$product->delete()) {
                throw new ToolException('The product is deleted, but PrestaShop stopped before deleting all the data linked to it.', 'Nothing to call again: the product no longer exists. A module may have stopped the deletion: the shop logs may say which.');
            }
        }

        // Product::delete() removes the stock, then the combinations: each one writes the total stock again.
        $this->db->delete('stock_available', '`id_product` = ' . $idProduct);
        // Product::delete() of PrestaShop 8.1.0 leaves the carriers.
        $this->db->delete('product_carrier', '`id_product` = ' . $idProduct);
        if ([] !== $imageIds) {
            $this->db->delete(ProductImageAttacher::FINGERPRINT_TABLE, '`id_image` IN (' . implode(', ', $imageIds) . ')');
        }

        return true;
    }

    private function isOnAnotherShop(int $idProduct, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT `id_shop` FROM `' . _DB_PREFIX_ . 'product_shop` WHERE `id_product` = ' . $idProduct . ' AND `id_shop` <> ' . $idShop,
            false
        );
    }

    private function exists(int $idProduct): bool
    {
        return (bool) $this->db->getValue('SELECT `id_product` FROM `' . _DB_PREFIX_ . 'product` WHERE `id_product` = ' . $idProduct, false);
    }
}
