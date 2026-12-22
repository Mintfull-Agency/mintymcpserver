<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\PrettyBlocks\DynamicZones;
use PHPUnit\Framework\TestCase;

class DynamicZonesTest extends TestCase
{
    public function testNativeBlock_DescriptionZones_ReturnTheirNativeBlock(): void
    {
        self::assertSame('prettyblocks_product_description', DynamicZones::nativeBlock('product-description-12'));
        self::assertSame('prettyblocks_product_description_short', DynamicZones::nativeBlock('product-description-short-12'));
        self::assertSame('prettyblocks_category_description', DynamicZones::nativeBlock('category-description-3'));
        self::assertSame('prettyblocks_cms_content', DynamicZones::nativeBlock('cms-description-8'));
    }

    public function testNativeBlock_OrdinaryZone_ReturnsNull(): void
    {
        self::assertNull(DynamicZones::nativeBlock('displayHome'));
        self::assertNull(DynamicZones::nativeBlock('product-header-12'));
    }

    public function testEntity_DescriptionZones_NameTheVariableOfTheirNativeBlock(): void
    {
        self::assertSame(['variable' => 'product', 'id' => 12], DynamicZones::entity('product-description-12'));
        self::assertSame(['variable' => 'product', 'id' => 12], DynamicZones::entity('product-description-short-12'));
        self::assertSame(['variable' => 'category', 'id' => 3], DynamicZones::entity('category-description-3'));
        self::assertSame(['variable' => 'cms', 'id' => 8], DynamicZones::entity('cms-description-8'));
        self::assertNull(DynamicZones::entity('displayHome'));
        self::assertNull(DynamicZones::entity('product-header-12'));
    }
}
