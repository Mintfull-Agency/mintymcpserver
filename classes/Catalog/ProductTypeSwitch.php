<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;

/**
 * What PrestaShop's ProductTypeUpdater does for a standard <=> virtual switch, on the
 * Product object before it is saved. The other types (combinations, pack) carry data this
 * module does not manage: switching to or from them stays in the back office.
 */
class ProductTypeSwitch
{
    public const TYPE_STANDARD = 'standard';
    public const TYPE_VIRTUAL = 'virtual';

    public const TYPES = [self::TYPE_STANDARD, self::TYPE_VIRTUAL];

    public function __construct(private readonly CatalogRepository $catalog)
    {
    }

    public function apply(\Product $product, string $type, int $idShop, bool $isCreation): void
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentsException(sprintf('Argument "product_type" must be one of: %s.', implode(', ', self::TYPES)));
        }

        $idProduct = (int) $product->id;
        $current = $isCreation ? self::TYPE_STANDARD : $product->getProductType();
        if ($current === $type) {
            return;
        }

        // The stored type can lag behind on products migrated from 1.7: check the data too, in every
        // shop (the type columns are global, Product::hasCombinations() only sees the context shop).
        $hasCombinations = !$isCreation && $this->catalog->hasCombinationsInAnyShop($idProduct);
        $inBackOfficeOnly = !in_array($current, self::TYPES, true)
            || $hasCombinations
            || (!$isCreation && $this->catalog->isPack($idProduct));
        if ($inBackOfficeOnly) {
            throw new InvalidArgumentsException(
                sprintf(
                    'Product #%d is a "%s" product: this tool only switches between standard and virtual.',
                    $idProduct,
                    in_array($current, self::TYPES, true) ? ($hasCombinations ? 'combinations' : 'pack') : $current
                ),
                $hasCombinations
                    ? 'A product with combinations becomes standard when all its combinations are deleted (combinations_delete with all true, '
                    . 'which cannot be undone: ask the user first). Nothing was changed.'
                    : 'Change the type in the back office (Catalog > Products > the product, type selector): '
                    . 'it removes the combinations or the pack content first. Nothing was changed.'
            );
        }

        if (self::TYPE_VIRTUAL === $current && $this->catalog->hasDownloadableFile($idProduct)) {
            throw new InvalidArgumentsException(
                sprintf('Product #%d has a downloadable file: switching it to standard would delete the file.', $idProduct),
                'Remove the file in the back office (Virtual product tab) or change the type there, then retry. Nothing was changed.'
            );
        }

        // A virtual product cannot have an ecotax: the core folds it into the price of every shop.
        // This tool writes one shop: it does the same only when no other shop has an ecotax to fold.
        if (self::TYPE_VIRTUAL === $type && !$isCreation && $this->catalog->hasEcotaxInOtherShops($idProduct, $idShop)) {
            throw new InvalidArgumentsException(
                sprintf('Product #%d has an ecotax in another shop: switching it to virtual would leave it there.', $idProduct),
                'Change the type in the back office, in "All shops" context: PrestaShop then folds the ecotax into each price. Nothing was changed.'
            );
        }

        $product->product_type = $type;
        $product->is_virtual = self::TYPE_VIRTUAL === $type;
        $product->cache_is_pack = false;
        if (self::TYPE_VIRTUAL === $type && (float) $product->ecotax > 0) {
            $product->price = (float) $product->price + (float) $product->ecotax;
            $product->ecotax = 0.0;
        }
    }
}
