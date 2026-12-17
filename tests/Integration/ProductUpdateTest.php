<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

final class ProductUpdateTest extends IntegrationTestCase
{
    /** Columns any update touches. */
    private const IGNORED = ['date_upd'];

    public function testProductUpdate_ReferenceAndPrice_ChangesOnlyThoseColumns(): void
    {
        $before = self::snapshot();
        // New values derived from the current ones, so that the test also passes on a shop kept from a previous run.
        $price = (float) $before['shop']['price'];
        $reference = sprintf('it-8-%d', (int) ($price * 100));
        $newPrice = self::num($price + 1.25);
        self::tool('product_update', ['id_product' => 8, 'reference' => $reference, 'price_tax_excl' => $newPrice]);
        $after = self::snapshot();

        self::assertSame(['price', 'reference'], self::changed($before['product'], $after['product']), 'ps_product columns changed');
        self::assertSame(['price'], self::changed($before['shop'], $after['shop']), 'ps_product_shop columns changed');
        self::assertSame(
            [$reference, $newPrice, $newPrice],
            [$after['product']['reference'], self::num($after['product']['price']), self::num($after['shop']['price'])],
            'new values'
        );
        self::assertSame($before['texts'], $after['texts'], 'ps_product_lang unchanged');
        self::assertSame($before['stock'], $after['stock'], 'stock unchanged');
    }

    /**
     * @return array{product: array<string, string|null>, shop: array<string, string|null>, texts: list<array<string, string|null>>, stock: int}
     */
    private static function snapshot(): array
    {
        return [
            'product' => self::one('SELECT * FROM ps_product WHERE id_product = 8'),
            'shop' => self::one('SELECT * FROM ps_product_shop WHERE id_product = 8 AND id_shop = 1'),
            'texts' => self::rows('SELECT * FROM ps_product_lang WHERE id_product = 8 ORDER BY id_lang, id_shop'),
            'stock' => self::stock(8),
        ];
    }

    /**
     * @param array<string, string|null> $old
     * @param array<string, string|null> $new
     *
     * @return list<string>
     */
    private static function changed(array $old, array $new): array
    {
        $changed = [];
        foreach ($old as $column => $value) {
            // Strict: array_diff_assoc() would see no change from NULL to ''.
            if ($value !== $new[$column] && !in_array($column, self::IGNORED, true)) {
                $changed[] = $column;
            }
        }
        sort($changed);

        return $changed;
    }
}
