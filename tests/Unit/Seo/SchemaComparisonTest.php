<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\SchemaComparison;
use PHPUnit\Framework\TestCase;

final class SchemaComparisonTest extends TestCase
{
    private const SHOP = [
        'name' => 'Baume démaquillant',
        'brand' => 'Mintfull',
        'reference' => 'BAU-125',
        'ean13' => '3760000000017',
        'upc' => '',
        'isbn' => '',
        'mpn' => 'MPN-1',
        'price' => 24.9,
        'currency' => 'EUR',
        'availability' => ['InStock'],
    ];

    public function testCompare_MatchingPage_HasNoMismatch(): void
    {
        $result = SchemaComparison::compare([['@type' => 'BreadcrumbList'], [
            '@type' => 'Product',
            'name' => 'Baume démaquillant - 125 ml',
            'brand' => ['@type' => 'Brand', 'name' => 'Mintfull'],
            'sku' => 'BAU-125',
            'gtin13' => '3760000000017',
            'mpn' => 'MPN-1',
            'offers' => ['@type' => 'Offer', 'price' => '24.90', 'priceCurrency' => 'EUR', 'availability' => 'https://schema.org/InStock'],
        ]], self::SHOP);

        self::assertSame(['BreadcrumbList', 'Product'], $result['found']);
        self::assertSame([], $result['mismatches']);
        self::assertSame([], $result['missing']);
        self::assertSame('InStock', $result['offer']['availability'] ?? null);
    }

    public function testCompare_StalePage_ReportsMismatchesAndMissingFields(): void
    {
        $result = SchemaComparison::compare([[
            '@type' => ['Product'],
            'name' => 'Old name',
            'sku' => 'BAU-125',
            'offers' => [['price' => 19.9, 'priceCurrency' => 'EUR', 'availability' => 'OutOfStock']],
        ]], self::SHOP);

        self::assertSame(['name', 'price', 'availability'], array_column($result['mismatches'], 'field'));
        self::assertSame(['brand', 'gtin', 'mpn'], array_column($result['missing'], 'field'));
    }

    public function testCompare_NoProduct_SaysSo(): void
    {
        $result = SchemaComparison::compare([['@type' => 'Organization']], self::SHOP);

        self::assertNull($result['product']);
        self::assertSame(['Organization'], $result['found']);
    }

    public function testExpectedAvailability_StockSituations_GiveThePrintedValue(): void
    {
        self::assertSame(['Discontinued'], SchemaComparison::expectedAvailability(false, true, 5, false));
        self::assertSame(['InStock'], SchemaComparison::expectedAvailability(true, false, 0, false));
        self::assertSame(['OutOfStock'], SchemaComparison::expectedAvailability(true, true, 0, false));
        self::assertContains('BackOrder', SchemaComparison::expectedAvailability(true, true, 0, true));
    }
}
