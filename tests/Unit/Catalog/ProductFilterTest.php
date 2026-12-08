<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductFilter;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\TestCase;

class ProductFilterTest extends TestCase
{
    public function testFromArray_FullSelection_KeepsEveryCriterion(): void
    {
        $filter = ProductFilter::fromArray([
            'product_ids' => [3, '4', 3],
            'references' => [' REF1 ', '', 'REF2'],
            'eans' => '3760123456789',
            'manufacturer_ids' => 7,
            'category_ids' => [12],
            'name_contains' => ' SPF ',
            'features' => [['feature' => 'Skin type', 'value' => 'Dry']],
            'price_min' => '10',
            'price_max' => 30,
            'in_stock' => true,
            'active' => false,
            'has_images' => false,
            'carrier_ids' => [12, '3'],
            'has_carriers' => true,
        ]);

        self::assertSame([3, 4], $filter->productIds);
        self::assertSame(['REF1', 'REF2'], $filter->references);
        self::assertSame(['3760123456789'], $filter->eans);
        self::assertSame([7], $filter->manufacturerIds);
        self::assertSame([12], $filter->categoryIds);
        self::assertSame('SPF', $filter->nameContains);
        self::assertSame([['feature' => 'Skin type', 'value' => 'Dry']], $filter->features);
        self::assertSame(10.0, $filter->priceMin);
        self::assertSame(30.0, $filter->priceMax);
        self::assertTrue($filter->inStock);
        self::assertFalse($filter->active);
        self::assertFalse($filter->hasImages);
        self::assertSame([12, 3], $filter->carrierIds);
        self::assertTrue($filter->hasCarriers);
        self::assertFalse($filter->isEmpty());
        self::assertFalse(ProductFilter::fromArray(['has_carriers' => false])->isEmpty());
        self::assertFalse(ProductFilter::fromArray(['carrier_ids' => [12]])->isEmpty());
        self::assertFalse(ProductFilter::fromArray(['has_images' => false])->isEmpty());
        self::assertFalse(ProductFilter::fromArray(['eans' => ['3760123456789']])->isEmpty());
    }

    public function testFromArray_NoCriterion_IsEmpty(): void
    {
        self::assertTrue(ProductFilter::fromArray([])->isEmpty());
        self::assertTrue(ProductFilter::fromArray(['references' => [''], 'name_contains' => ' '])->isEmpty());
    }

    /**
     * @dataProvider invalidFilters
     *
     * @param array<string, mixed> $filters
     */
    public function testFromArray_InvalidCriterion_Throws(array $filters): void
    {
        $this->expectException(InvalidArgumentsException::class);
        ProductFilter::fromArray($filters);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidFilters(): array
    {
        return [
            'unknown criterion' => [['brand' => 'X']],
            'zero id' => [['product_ids' => [0]]],
            'text id' => [['manufacturer_ids' => ['abc']]],
            'negative price' => [['price_min' => -1]],
            'min above max' => [['price_min' => 20, 'price_max' => 10]],
            'flag as text' => [['in_stock' => 'yes']],
            'feature without value' => [['features' => [['feature' => 'Skin type']]]],
            'name as list' => [['name_contains' => ['a']]],
            'carrier name instead of id' => [['carrier_ids' => ['Colissimo']]],
            'has_carriers as text' => [['has_carriers' => 'no']],
        ];
    }
}
