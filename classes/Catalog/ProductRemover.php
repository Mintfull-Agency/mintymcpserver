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
        $finished = true;
        if (!$deleted) {
            if ($this->exists($idProduct)) {
                return false;
            }
            $imagesRemoved = $this->removeImages($idProduct, $imageIds);
            $finished = $this->deleteAgain($product, $idProduct) && $imagesRemoved;
        }

        // The product row is gone whatever the second call did: its own rows go with it.
        // Product::delete() removes the stock, then the combinations: each one writes the total stock again.
        $this->db->delete('stock_available', '`id_product` = ' . $idProduct);
        // Product::delete() of PrestaShop 8.1.0 leaves the carriers.
        $this->db->delete('product_carrier', '`id_product` = ' . $idProduct);
        if ([] !== $imageIds) {
            $this->db->delete(ProductImageAttacher::FINGERPRINT_TABLE, '`id_image` IN (' . implode(', ', $imageIds) . ')');
        }

        if (!$finished) {
            throw new ToolException('The product is deleted, but PrestaShop stopped before deleting all the data linked to it.', 'Nothing to call again: the product no longer exists. A module may have stopped the deletion: the shop logs may say which.');
        }

        return true;
    }

    /**
     * Deletes the images that stopped the core. The product row is already gone: a failure here must not
     * skip the cleanup of its other rows, it only makes the deletion partial.
     *
     * @param list<int> $imageIds
     */
    private function removeImages(int $idProduct, array $imageIds): bool
    {
        try {
            $removed = $this->images->removeImages($idProduct, $imageIds);
        } catch (\Throwable $e) {
            $this->logger->error('The images of a deleted product could not be deleted: ' . $e->getMessage(), ['id_product' => $idProduct, 'id_images' => implode(', ', $imageIds)]);

            return false;
        }
        if (!$removed) {
            $this->logger->warning('Some images of a deleted product could not be deleted.', ['id_product' => $idProduct, 'id_images' => implode(', ', $imageIds)]);
        }

        return $removed;
    }

    /**
     * Calls the core again once the images are out of the way. What stopped it the first time may not have
     * been an image (a module hooked on the deletion, for instance) and stop it again.
     */
    private function deleteAgain(\Product $product, int $idProduct): bool
    {
        try {
            return (bool) $product->delete();
        } catch (\Throwable $e) {
            $this->logger->error('The core stopped again while deleting a product: ' . $e->getMessage(), ['id_product' => $idProduct]);

            return false;
        }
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
