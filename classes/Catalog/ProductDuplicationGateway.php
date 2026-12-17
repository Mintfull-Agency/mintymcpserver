<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Catalog\Images\ImageRemover;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Support\ObjectValidator;
use PrestaShop\PrestaShop\Adapter\Configuration as ConfigurationAdapter;
use PrestaShop\PrestaShop\Core\Image\ImageFormatConfiguration;

/**
 * The core calls behind product_duplicate.
 *
 * On PrestaShop 8.1 to 9.2 the back office duplicates a product with DuplicateProductCommand,
 * handled by the ProductDuplicator service of the Symfony container. The MCP endpoint is a legacy
 * front controller: that container (and its command bus) is not booted there, so the duplication
 * follows the legacy path of AdminProductsController::processDuplicate(): the Product ObjectModel,
 * then the static duplicate helpers of the core, which still exist with the same signatures on
 * 8.1, 9.0, 9.1 and 9.2. The steps the 8.1+ service added to that path are taken too, with their
 * own core helpers: carriers, attachments, the out-of-stock behaviour, the "copy of" name and the
 * actionAdminDuplicateBefore / actionAdminDuplicateAfter hooks.
 *
 * The objects the helpers create through an ObjectModel (product, combinations, images, specific
 * prices) run the actionObject*AddAfter hooks, so the history records them and change_revert
 * deletes the copy; what they insert by SQL (categories, features, tags...) is deleted with it by
 * Product::delete().
 *
 * Everything is written on the shop of the token (the shop context the endpoint sets): the copy is
 * on that shop only, as the back office duplicates in a single shop context.
 */
class ProductDuplicationGateway
{
    /** Name pattern of the core (ProductDuplicator::getNewProductName()), domain Admin.Catalog.Feature. */
    public const COPY_PATTERN = 'copy of %s';

    public function __construct(
        private readonly ModuleLogger $logger,
        private readonly ?\Db $db = null,
    ) {
    }

    /**
     * Formats generated for each product image (ImageType "products"), the files a copied image takes besides its original.
     */
    public function productImageFormats(): int
    {
        $types = \ImageType::getImagesTypes('products');

        return is_array($types) ? count($types) : 0;
    }

    /**
     * The "copy of %s" pattern in this language, as the back office translates it.
     */
    public function copyNamePattern(int $idLang): string
    {
        try {
            $locale = \Language::getLocaleById($idLang);
            $pattern = (string) \Context::getContext()->getTranslator()->trans(self::COPY_PATTERN, [], 'Admin.Catalog.Feature', $locale);
        } catch (\Throwable $e) {
            $this->logger->warning('product_duplicate: the "copy of" pattern could not be translated, the English one is used', [
                'id_lang' => $idLang,
                'error' => $e->getMessage(),
            ]);

            return self::COPY_PATTERN;
        }

        // Used with sprintf(): one %s and no other placeholder, or a broken translation would throw.
        return 1 === substr_count($pattern, '%s') && 1 === substr_count($pattern, '%') ? $pattern : self::COPY_PATTERN;
    }

    /**
     * Image formats the shop generates besides JPEG (WebP, AVIF: Design > Image settings). Image::duplicateProductImages()
     * copies the .jpg files only.
     *
     * @return list<string>
     */
    public function extraImageFormats(): array
    {
        try {
            $formats = class_exists(ImageFormatConfiguration::class)
                ? (new ImageFormatConfiguration(new ConfigurationAdapter()))->getGenerationFormats()
                : [];
        } catch (\Throwable $e) {
            $this->logger->warning('product_duplicate: the image formats of the shop could not be read', ['error' => $e->getMessage()]);

            return [];
        }

        return array_values(array_filter(array_map('strval', $formats), static fn (string $format): bool => 'jpg' !== $format));
    }

    public function linkRewrite(string $text): string
    {
        return (string) \Tools::str2url($text);
    }

    public function isValidName(string $name): bool
    {
        return (bool) \Validate::isCatalogName($name);
    }

    /**
     * Duplicates the product on the shop, disabled, and returns the id of the copy.
     *
     * @param array<int, string> $names by id_lang
     * @param array<int, string> $linkRewrites by id_lang
     *
     * @throws ToolException when a step fails (the half-made copy is deleted again)
     */
    public function duplicate(int $idSource, int $idShop, array $names, array $linkRewrites, bool $withImages, int $idEmployee): int
    {
        // The context the endpoint runs in; Product::duplicateAttributes() reads the combinations of
        // the context shop, and the combinations and images are created on the context shops.
        \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);

        $copy = new \Product($idSource, false, null, $idShop);
        if (!\Validate::isLoadedObject($copy)) {
            throw new NotFoundException(sprintf('Product #%d does not exist.', $idSource));
        }
        $visibility = (string) $copy->visibility;

        $copy->id = null;
        $copy->id_shop_default = $idShop;
        $copy->id_shop_list = [$idShop];
        $copy->active = false;
        $copy->indexed = false;
        // Set again by Product::updateDefaultAttribute() once the combinations are copied.
        $copy->cache_default_attribute = 0;
        $copy->name = $names + (is_array($copy->name) ? $copy->name : []);
        $copy->link_rewrite = $linkRewrites + (is_array($copy->link_rewrite) ? $copy->link_rewrite : []);
        ObjectValidator::assertValid($copy, ['link_rewrite' => 'name'], 'Nothing was created.');

        $context = ['id_product_source' => $idSource, 'id_shop' => $idShop];
        $this->hook('actionAdminDuplicateBefore', ['id_product' => $idSource]);

        try {
            $added = (bool) $copy->add();
        } catch (\PrestaShopException $e) {
            $this->logger->error('product_duplicate: the copy could not be saved: ' . $e->getMessage(), $context, $idEmployee);
            $added = false;
        }
        if (!$added || (int) $copy->id <= 0) {
            throw new ToolException(
                'PrestaShop could not save the copy of the product (database error).',
                'Nothing was created. Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.'
            );
        }
        $idCopy = (int) $copy->id;
        $context['id_product_copy'] = $idCopy;

        // Safety net: a fatal error (max_execution_time on a large product) skips the catch below and the
        // history of the call; the half-made copy is deleted when the request ends instead of staying behind.
        $progress = new \ArrayObject(['finished' => false]);
        register_shutdown_function(function () use ($progress, $copy, $idShop, $context, $idEmployee): void {
            if (true === $progress['finished']) {
                return;
            }
            $this->logger->error('product_duplicate: the request ended before the copy was finished, the half-made copy is deleted', $context, $idEmployee);
            $this->deleteHalfMadeCopy($copy, $idShop, $context, $idEmployee);
        });

        $step = '';
        try {
            $combinationImages = $this->copyRelations($idSource, $idCopy, $step);
            $step = 'specific prices of the combinations';
            $this->removePricesOfSourceCombinations($idCopy);

            if ($copy->hasAttributes()) {
                $step = 'default combination';
                \Product::updateDefaultAttribute($idCopy);
            }
            if ($withImages) {
                $step = 'images';
                $this->assertDone(\Image::duplicateProductImages($idSource, $idCopy, $combinationImages), $step);
            }
            $step = 'shop associations';
            $this->removeRowsOfOtherShops($idCopy, $idShop);
            if ($withImages) {
                $step = 'images of other shops';
                $this->dropImagesNotOnShop($idSource, $idCopy, $idShop);
            }

            $step = 'out-of-stock behaviour';
            \StockAvailable::setProductOutOfStock($idCopy, (int) \StockAvailable::outOfStock($idSource, $idShop), $idShop);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('product_duplicate: copying the %s failed: %s', $step, $e->getMessage()), $context, $idEmployee);
            $progress['finished'] = true;
            $this->deleteHalfMadeCopy($copy, $idShop, $context, $idEmployee);

            throw new ToolException(
                sprintf('PrestaShop could not copy the %s of the product: the copy was deleted again.', $step),
                'Nothing was created. The administrator will find the error in Advanced Parameters > Logs; duplicate it from the back office to see the reason.'
            );
        }
        // The copy is complete and the history records it: from here on, nothing may delete it.
        $progress['finished'] = true;

        $this->afterCopy('actionProductAdd hook', $context, $idEmployee, fn () => $this->hook('actionProductAdd', ['id_product_old' => $idSource, 'id_product' => $idCopy, 'product' => $copy]));
        $this->afterCopy('actionAdminDuplicateAfter hook', $context, $idEmployee, fn () => $this->hook('actionAdminDuplicateAfter', ['id_product' => $idSource, 'id_product_new' => $idCopy]));
        if (in_array($visibility, ['both', 'search'], true) && \Configuration::get('PS_SEARCH_INDEXATION')) {
            $this->afterCopy('search indexation', $context, $idEmployee, static fn () => \Search::indexation(false, $idCopy));
        }

        return $idCopy;
    }

    /**
     * The helpers of AdminProductsController::processDuplicate(), in its order, then those of the 8.1+ service.
     *
     * @return array<string, mixed> the combination images Product::duplicateAttributes() returns
     */
    private function copyRelations(int $idSource, int $idCopy, string &$step): array
    {
        $step = 'categories';
        // With no category, the core helper would run an INSERT without values.
        if (\Product::getProductCategories($idSource) !== []) {
            $this->assertDone(\Category::duplicateProductCategories($idSource, $idCopy), $step);
        }
        $step = 'suppliers';
        $this->assertDone(\Product::duplicateSuppliers($idSource, $idCopy), $step);
        $step = 'combinations';
        $combinationImages = \Product::duplicateAttributes($idSource, $idCopy);
        $this->assertDone(false !== $combinationImages, $step);
        $step = 'group reductions';
        $this->assertDone(\GroupReduction::duplicateReduction($idSource, $idCopy), $step);
        $step = 'related products';
        $this->assertDone(\Product::duplicateAccessories($idSource, $idCopy), $step);
        $step = 'features';
        $this->assertDone(\Product::duplicateFeatures($idSource, $idCopy), $step);
        $step = 'specific prices';
        $this->assertDone(\Product::duplicateSpecificPrices($idSource, $idCopy), $step);
        $step = 'pack items';
        $this->assertDone(\Pack::duplicate($idSource, $idCopy), $step);
        $step = 'customization fields';
        $this->assertDone(\Product::duplicateCustomizationFields($idSource, $idCopy), $step);
        $step = 'tags';
        $this->assertDone(\Product::duplicateTags($idSource, $idCopy), $step);
        $step = 'virtual product file';
        $this->assertDone(\Product::duplicateDownload($idSource, $idCopy), $step);
        $step = 'carriers';
        $this->assertDone(\Product::duplicateCarriers($idSource, $idCopy), $step);
        $step = 'attachments';
        // Also sets the cache_attachments flag of the copy.
        $this->assertDone(\Product::duplicateAttachments($idSource, $idCopy), $step);

        return is_array($combinationImages) ? $combinationImages : [];
    }

    /**
     * The copy is on this shop only, but three core helpers write other shops too: duplicateCarriers()
     * copies the carriers of every shop, duplicateSpecificPrices() the specific prices of every shop, and
     * duplicateProductImages() calls duplicateShops() with the product id as an image id (core bug), which
     * can put the images on other shops. Dropped here, once the copy is made and before a rollback: the core
     * deletes the carriers of this shop only, and keeps the files and the row of an image another shop
     * still shows. Specific prices of every shop (id_shop 0) stay.
     */
    public function removeRowsOfOtherShops(int $idCopy, int $idShop): void
    {
        if (!\Shop::isFeatureActive()) {
            return;
        }
        $db = $this->db ?? \Db::getInstance();
        $otherShop = ' AND `id_shop` <> ' . (int) $idShop;
        $this->assertDone($db->delete('product_carrier', '`id_product` = ' . (int) $idCopy . $otherShop), 'carriers of other shops');
        $this->assertDone($db->delete('image_shop', '`id_product` = ' . (int) $idCopy . $otherShop), 'images of other shops');
        $this->assertDone(
            $db->delete('specific_price', '`id_product` = ' . (int) $idCopy . ' AND `id_shop` NOT IN (0, ' . (int) $idShop . ')'),
            'specific prices of other shops'
        );
    }

    /**
     * SpecificPrice::duplicate() gives a price of a combination to its copy, but keeps the id of the source
     * when that combination was not copied (it is not on this shop): the price would apply to nothing.
     */
    public function removePricesOfSourceCombinations(int $idCopy): void
    {
        $db = $this->db ?? \Db::getInstance();
        $this->assertDone($db->delete(
            'specific_price',
            '`id_product` = ' . (int) $idCopy . ' AND `id_product_attribute` <> 0 AND `id_product_attribute` NOT IN'
            . ' (SELECT `id_product_attribute` FROM `' . _DB_PREFIX_ . 'product_attribute` WHERE `id_product` = ' . (int) $idCopy . ')'
        ), 'specific prices of the combinations');
    }

    /**
     * Image::duplicateProductImages() clones every image of the product and Image::add() puts each clone on
     * this shop, even the images the source only shows on other shops: those clones are deleted again
     * (Image::delete() removes their files and combination links too), and the cover of the source on
     * this shop becomes the cover of the copy. Runs after removeRowsOfOtherShops(), so each clone is on
     * this shop only and its delete is complete.
     */
    public function dropImagesNotOnShop(int $idSource, int $idCopy, int $idShop): void
    {
        if (!\Shop::isFeatureActive()) {
            return;
        }
        $db = $this->db ?? \Db::getInstance();
        $sourceImages = $db->executeS(
            'SELECT i.`id_image`, i.`position`, IF(ish.`id_image` IS NULL, 0, 1) AS on_shop, COALESCE(ish.`cover`, 0) AS cover'
            . ' FROM `' . _DB_PREFIX_ . 'image` i'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'image_shop` ish ON ish.`id_image` = i.`id_image` AND ish.`id_shop` = ' . (int) $idShop
            . ' WHERE i.`id_product` = ' . (int) $idSource
        );
        $copyImages = $db->executeS(
            'SELECT `id_image`, `position` FROM `' . _DB_PREFIX_ . 'image` WHERE `id_product` = ' . (int) $idCopy
        );
        $plan = self::imagePlan(is_array($sourceImages) ? $sourceImages : [], is_array($copyImages) ? $copyImages : []);

        $remover = new ImageRemover($db, $this->logger);
        foreach ($plan['drop'] as $idImage) {
            $image = new \Image($idImage);
            $this->assertDone(\Validate::isLoadedObject($image) && $remover->remove($image), 'images of other shops');
        }
        if (null !== $plan['cover']) {
            \Image::deleteCover($idCopy);
            $cover = new \Image($plan['cover']);
            $cover->cover = true;
            $this->assertDone(\Validate::isLoadedObject($cover) && (bool) $cover->update(), 'cover image');
        }
    }

    /**
     * Pairs each image of the source with its clone (the clone keeps the position of the original), then
     * names the clones to delete (originals not on the shop) and the clone to make the cover (the cover of
     * the source on the shop), null when the source has none there.
     *
     * @param list<array<string, mixed>> $sourceImages id_image, position, on_shop, cover
     * @param list<array<string, mixed>> $copyImages id_image, position
     *
     * @return array{drop: list<int>, cover: int|null}
     */
    public static function imagePlan(array $sourceImages, array $copyImages): array
    {
        if (count($sourceImages) !== count($copyImages)) {
            throw new \RuntimeException(sprintf('%d images were copied for %d images of the product', count($copyImages), count($sourceImages)));
        }
        $order = static fn (array $a, array $b): int => [(int) $a['position'], (int) $a['id_image']] <=> [(int) $b['position'], (int) $b['id_image']];
        usort($sourceImages, $order);
        usort($copyImages, $order);

        $drop = [];
        $cover = null;
        foreach ($sourceImages as $index => $original) {
            $clone = (int) $copyImages[$index]['id_image'];
            if (!(bool) $original['on_shop']) {
                $drop[] = $clone;
            } elseif ((bool) $original['cover']) {
                $cover = $clone;
            }
        }

        return ['drop' => $drop, 'cover' => $cover];
    }

    /**
     * A step run once the copy is complete: its failure is logged, the copy stays (the history records it).
     *
     * @param array<string, int> $context
     */
    private function afterCopy(string $step, array $context, int $idEmployee, \Closure $run): void
    {
        try {
            $run();
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('product_duplicate: the %s failed after the copy was made, the copy is kept: %s', $step, $e->getMessage()), $context, $idEmployee);
        }
    }

    private function assertDone(mixed $result, string $step): void
    {
        if (false === $result || 0 === $result) {
            throw new \RuntimeException(sprintf('the core helper of the %s returned false', $step));
        }
    }

    /**
     * Deletes the copy whole, whatever step failed: what the core wrote on other shops first, then the
     * images (ImageRemover: their files may be half copied), then the product.
     *
     * @param array<string, int> $context
     */
    private function deleteHalfMadeCopy(\Product $copy, int $idShop, array $context, int $idEmployee): void
    {
        $idCopy = (int) $copy->id;
        try {
            $this->removeRowsOfOtherShops($idCopy, $idShop);
        } catch (\Throwable $e) {
            // The product is deleted all the same: less is left behind.
            $this->logger->error('product_duplicate: the rows of the half-made copy on other shops could not be deleted: ' . $e->getMessage(), $context, $idEmployee);
        }
        try {
            $db = $this->db ?? \Db::getInstance();
            $imagesDeleted = (new ImageRemover($db, $this->logger))->removeAllOf($idCopy);
            $deleted = (bool) $copy->delete() && $imagesDeleted
                // Product::delete() of PrestaShop 8.1.0 leaves the carriers.
                && $db->delete('product_carrier', '`id_product` = ' . $idCopy);
        } catch (\Throwable $e) {
            $this->logger->error('product_duplicate: the half-made copy could not be deleted: ' . $e->getMessage(), $context, $idEmployee);

            return;
        }
        if (!$deleted) {
            $this->logger->error('product_duplicate: the half-made copy could not be deleted', $context, $idEmployee);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function hook(string $name, array $params): void
    {
        \Hook::exec($name, $params);
    }
}
