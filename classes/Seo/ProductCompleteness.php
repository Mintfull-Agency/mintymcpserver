<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * How complete a product is for an assistant answering a buyer: the facts it needs to
 * recommend it (brand, codes, features, pictures, a real description, a price, availability).
 * Each criterion weighs the same.
 */
final class ProductCompleteness
{
    public const MIN_FEATURES = 3;
    public const MIN_IMAGES = 2;

    /** Criterion => what the merchant fills, under the back office label. */
    public const CRITERIA = [
        'brand' => 'Brand',
        'gtin' => 'GTIN / EAN-13, UPC or ISBN',
        'mpn' => 'MPN',
        'features' => 'Features (at least 3)',
        'images' => 'Images (at least 2)',
        'description' => 'Description (at least 150 words)',
        'price' => 'Retail price',
        'availability' => 'Quantity, or orders allowed when out of stock',
    ];

    /**
     * @param array{id_manufacturer: int, ean13: string, upc: string, isbn: string, mpn: string, features: int, images: int, description: string, price: float, quantity: int, orderable_out_of_stock: bool, stock_managed: bool} $product
     *
     * @return array{score: int, missing: list<array{field: string, on_screen: string}>}
     */
    public static function score(array $product): array
    {
        $met = [
            'brand' => $product['id_manufacturer'] > 0,
            'gtin' => '' !== trim($product['ean13']) || '' !== trim($product['upc']) || '' !== trim($product['isbn']),
            'mpn' => '' !== trim($product['mpn']),
            'features' => $product['features'] >= self::MIN_FEATURES,
            'images' => $product['images'] >= self::MIN_IMAGES,
            'description' => TextChecks::words($product['description']) >= TextChecks::CONTENT_MIN_WORDS,
            'price' => $product['price'] > 0,
            'availability' => !$product['stock_managed'] || $product['quantity'] > 0 || $product['orderable_out_of_stock'],
        ];
        $missing = [];
        foreach ($met as $criterion => $ok) {
            if (!$ok) {
                $missing[] = ['field' => $criterion, 'on_screen' => self::CRITERIA[$criterion]];
            }
        }

        return [
            'score' => (int) round(100 * (count($met) - count($missing)) / count($met)),
            'missing' => $missing,
        ];
    }
}
