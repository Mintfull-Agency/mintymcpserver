<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Deletes an image whole, in two cases where Image::delete() stops once its rows are gone, with the
 * thumbnails still there:
 * - the original file is missing (lost long ago, or a copy killed half way: the core copies the
 *   original after the thumbnails): it answers false;
 * - PrestaShop 8.1.0 asks the Symfony container, which a front controller does not have, for the image
 *   formats: it throws an \Error.
 *
 * Product::delete() gives up in both cases too, and leaves the categories, features, specific prices...
 * of a product that no longer exists: see ProductRemover.
 */
class ImageRemover
{
    public function __construct(
        private readonly \Db $db,
        private readonly ModuleLogger $logger,
        private readonly ?string $directory = null,
    ) {
    }

    /**
     * True when the image is gone, or only taken off the shops of the delete while another one shows it.
     *
     * @param \Image $image loaded, with the shops to take it off in id_shop_list when they are not those of the context
     */
    public function remove(\Image $image): bool
    {
        $idImage = (int) $image->id;
        $idProduct = (int) $image->id_product;

        return $this->finish($idImage, $idProduct, static fn (): bool => (bool) $image->delete());
    }

    /**
     * Deletes every image of a product that is about to be deleted from its last shop.
     */
    public function removeAllOf(int $idProduct): bool
    {
        return $this->removeImages($idProduct, $this->imagesOf($idProduct));
    }

    /**
     * @return list<int> every image of the product, whatever shop shows it
     */
    public function imagesOf(int $idProduct): array
    {
        $rows = $this->db->executeS('SELECT `id_image` FROM `' . _DB_PREFIX_ . 'image` WHERE `id_product` = ' . $idProduct, true, false);

        return array_map(static fn (array $row): int => (int) $row['id_image'], is_array($rows) ? array_values($rows) : []);
    }

    /**
     * Deletes these images, and the files of those whose rows the core already deleted before it stopped.
     *
     * @param list<int> $imageIds images of the product, or that were
     */
    public function removeImages(int $idProduct, array $imageIds): bool
    {
        $removed = true;
        foreach ($imageIds as $idImage) {
            if (!$this->exists($idImage)) {
                $removed = $this->finish($idImage, $idProduct, static fn (): bool => false) && $removed;
                continue;
            }
            $image = new \Image($idImage);
            $removed = \Validate::isLoadedObject($image) && $this->remove($image) && $removed;
        }

        return $removed;
    }

    /**
     * Runs the delete of the core, then finishes it when it stopped after the rows of the image.
     *
     * @param \Closure(): bool $delete
     */
    public function finish(int $idImage, int $idProduct, \Closure $delete): bool
    {
        try {
            if ($delete()) {
                return true;
            }
        } catch (\Error $e) {
            if ($this->exists($idImage)) {
                throw $e;
            }
            $this->logger->warning('The core stopped while deleting the files of an image, they are deleted here: ' . $e->getMessage(), ['id_image' => $idImage, 'id_product' => $idProduct]);
        }
        if ($this->exists($idImage)) {
            return false;
        }
        $this->deleteFiles($idImage);
        $this->db->execute('SET @position:=0', false);

        return (bool) $this->db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'image` SET `position` = (@position:=@position+1) WHERE `id_product` = ' . $idProduct . ' ORDER BY `position` ASC'
        );
    }

    private function exists(int $idImage): bool
    {
        return (bool) $this->db->getValue('SELECT `id_image` FROM `' . _DB_PREFIX_ . 'image` WHERE `id_image` = ' . $idImage, false);
    }

    /**
     * img/p/1/2/3/123*.*, the layout of Image::getImgFolderStatic(). The folder stays, with its index.php,
     * when it holds the folders of other images (1230 to 1239).
     */
    private function deleteFiles(int $idImage): void
    {
        $folder = rtrim($this->directory ?? _PS_PRODUCT_IMG_DIR_, '/') . '/' . implode('/', str_split((string) $idImage)) . '/';
        foreach (array_merge(glob($folder . $idImage . '-*') ?: [], glob($folder . $idImage . '.*') ?: []) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (!is_dir($folder) || [] !== array_diff(scandir($folder) ?: ['?'], ['.', '..', 'index.php', 'fileType'])) {
            return;
        }
        foreach (['index.php', 'fileType'] as $name) {
            if (is_file($folder . $name)) {
                unlink($folder . $name);
            }
        }
        rmdir($folder);
    }
}
