<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductMatcher;
use PHPUnit\Framework\TestCase;

class ProductMatcherTest extends TestCase
{
    public function testGroup_RowsKeyedByTheGivenKey_CollectsEveryProduct(): void
    {
        // MySQL matched "abc-12" against both "ABC-12" (product 3) and "abc-12" (product 4): ambiguous.
        $grouped = ProductMatcher::group([
            ['k' => 'abc-12', 'id_product' => '3'],
            ['k' => 'abc-12', 'id_product' => '4'],
            ['k' => 'abc-12', 'id_product' => '3'],
            ['k' => 'REF-9', 'id_product' => '7'],
        ]);

        self::assertSame(['abc-12' => [3, 4], 'REF-9' => [7]], $grouped);
    }
}
