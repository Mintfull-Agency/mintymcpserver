<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerMessage;

use Mintfull\MintyMcpServer\CustomerMessage\DiscountTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiscountTargetTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, DiscountTarget}>
     */
    public static function rows(): iterable
    {
        yield 'percent on the order' => [['reduction_percent' => '20.00', 'reduction_amount' => '0.00', 'reduction_product' => '0'], DiscountTarget::ORDER];
        yield 'percent on the cheapest product' => [['reduction_percent' => '20.00', 'reduction_amount' => '0.00', 'reduction_product' => '-1'], DiscountTarget::CHEAPEST_PRODUCT];
        yield 'percent on the selected products' => [['reduction_percent' => '20.00', 'reduction_amount' => '0.00', 'reduction_product' => '-2'], DiscountTarget::SELECTED_PRODUCTS];
        yield 'amount on one product' => [['reduction_percent' => '0.00', 'reduction_amount' => '5.00', 'reduction_product' => '12'], DiscountTarget::ONE_PRODUCT];
        yield 'free shipping only, product left from a former edit' => [['reduction_percent' => '0.00', 'reduction_amount' => '0.00', 'reduction_product' => '12'], DiscountTarget::ORDER];
        yield 'no reduction_product column' => [['reduction_percent' => '10.00'], DiscountTarget::ORDER];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('rows')]
    public function testOf_CartRuleRow_ReturnsWhatTheDiscountAppliesTo(array $row, DiscountTarget $expected): void
    {
        self::assertSame($expected, DiscountTarget::of($row));
    }
}
