<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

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

    public function __construct(private readonly ModuleLogger $logger)
    {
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

        $step = '';
        try {
            $combinationImages = $this->copyRelations($idSource, $idCopy, $step);

            if ($copy->hasAttributes()) {
                $step = 'default combination';
                \Product::updateDefaultAttribute($idCopy);
            }
            if ($withImages) {
                $step = 'images';
                $this->assertDone(\Image::duplicateProductImages($idSource, $idCopy, $combinationImages), $step);
            }

            $step = 'out-of-stock behaviour';
            \StockAvailable::setProductOutOfStock($idCopy, (int) \StockAvailable::outOfStock($idSource, $idShop), $idShop);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('product_duplicate: copying the %s failed: %s', $step, $e->getMessage()), $context, $idEmployee);
            $this->deleteHalfMadeCopy($copy, $context, $idEmployee);

            throw new ToolException(
                sprintf('PrestaShop could not copy the %s of the product: the copy was deleted again.', $step),
                'Nothing was created. The administrator will find the error in Advanced Parameters > Logs; duplicate it from the back office to see the reason.'
            );
        }

        $this->hook('actionProductAdd', ['id_product_old' => $idSource, 'id_product' => $idCopy, 'product' => $copy]);
        $this->hook('actionAdminDuplicateAfter', ['id_product' => $idSource, 'id_product_new' => $idCopy]);

        if (in_array($visibility, ['both', 'search'], true) && \Configuration::get('PS_SEARCH_INDEXATION')) {
            \Search::indexation(false, $idCopy);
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

    private function assertDone(mixed $result, string $step): void
    {
        if (false === $result || 0 === $result) {
            throw new \RuntimeException(sprintf('the core helper of the %s returned false', $step));
        }
    }

    /**
     * @param array<string, int> $context
     */
    private function deleteHalfMadeCopy(\Product $copy, array $context, int $idEmployee): void
    {
        try {
            $deleted = (bool) $copy->delete();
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
