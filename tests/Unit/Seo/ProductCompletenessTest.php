<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\ProductCompleteness;
use PHPUnit\Framework\TestCase;

final class ProductCompletenessTest extends TestCase
{
    public function testScore_CompleteProduct_Scores100(): void
    {
        self::assertSame(['score' => 100, 'missing' => []], ProductCompleteness::score(self::product()));
    }

    public function testScore_BareProduct_NamesWhatIsMissing(): void
    {
        $result = ProductCompleteness::score(self::product([
            'id_manufacturer' => 0, 'ean13' => '', 'mpn' => ' ', 'features' => 2, 'images' => 1,
            'description' => '<p>Short.</p>', 'price' => 0.0, 'quantity' => 0,
        ]));

        self::assertSame(0, $result['score']);
        self::assertSame(array_keys(ProductCompleteness::CRITERIA), array_column($result['missing'], 'field'));
    }

    public function testScore_OutOfStockButOrderable_IsAvailable(): void
    {
        $result = ProductCompleteness::score(self::product(['quantity' => 0, 'orderable_out_of_stock' => true, 'upc' => '012345678905', 'ean13' => '']));

        self::assertSame(100, $result['score']);
    }

    public function testScore_HalfComplete_IsRounded(): void
    {
        $result = ProductCompleteness::score(self::product(['id_manufacturer' => 0, 'ean13' => '', 'mpn' => '']));

        self::assertSame(63, $result['score']);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{id_manufacturer: int, ean13: string, upc: string, isbn: string, mpn: string, features: int, images: int, description: string, price: float, quantity: int, orderable_out_of_stock: bool, stock_managed: bool}
     */
    private static function product(array $overrides = []): array
    {
        /** @var array{id_manufacturer: int, ean13: string, upc: string, isbn: string, mpn: string, features: int, images: int, description: string, price: float, quantity: int, orderable_out_of_stock: bool, stock_managed: bool} */
        return $overrides + [
            'id_manufacturer' => 3,
            'ean13' => '3760000000017',
            'upc' => '',
            'isbn' => '',
            'mpn' => 'MPN-1',
            'features' => 4,
            'images' => 3,
            'description' => str_repeat('mot ', 160),
            'price' => 24.9,
            'quantity' => 5,
            'orderable_out_of_stock' => false,
            'stock_managed' => true,
        ];
    }
}
