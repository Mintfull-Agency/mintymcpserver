<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

use Mintfull\MintyMcpServer\Catalog\ProductRedirect;

/**
 * Normalised product changes coming from a tool call.
 */
final class ProductChanges
{
    /**
     * @param array<string, scalar|null> $scalarFields Product property => value (null clears a nullable field: low_stock_threshold)
     * @param array<string, array<int, string>> $langFields Product property => [id_lang => value]
     * @param list<int>|null $categoryIds replaces the product categories when not null
     * @param string|null $productType 'standard' or 'virtual', changes the product type when not null
     * @param list<int>|null $accessoryIds replaces the related products (accessories) when not null
     * @param array<int, list<string>>|null $tags id_lang => tags, replaces the tags of these languages when not null
     * @param float|null $priceTaxIncl retail price tax included, turned into the tax excluded price of the product's tax rules group
     * @param int|null $outOfStock out-of-stock behaviour of the stock line (0 deny, 1 allow, 2 shop default)
     * @param ProductRedirect|null $redirect page of the product while it is disabled
     */
    public function __construct(
        public readonly array $scalarFields,
        public readonly array $langFields,
        public readonly ?array $categoryIds,
        public readonly ?int $idCategoryDefault,
        public readonly ?int $idTaxRulesGroup,
        public readonly ?int $idManufacturer,
        public readonly ?int $quantity,
        public readonly ?string $productType = null,
        public readonly ?array $accessoryIds = null,
        public readonly ?array $tags = null,
        public readonly ?float $priceTaxIncl = null,
        public readonly ?int $outOfStock = null,
        public readonly ?ProductRedirect $redirect = null,
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->scalarFields
            && [] === $this->langFields
            && null === $this->categoryIds
            && null === $this->idCategoryDefault
            && null === $this->quantity
            && null === $this->productType
            && null === $this->accessoryIds
            && null === $this->tags
            && null === $this->priceTaxIncl
            && null === $this->outOfStock
            && null === $this->redirect;
    }
}
