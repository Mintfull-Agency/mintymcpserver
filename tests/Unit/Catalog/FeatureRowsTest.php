<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\FeatureRows;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\TestCase;

class FeatureRowsTest extends TestCase
{
    public function testFromArray_ValidRows_KeepsTheKeyAndTrims(): void
    {
        $rows = FeatureRows::fromArray([
            ['ean13' => ' 3760001234567 ', 'feature' => ' Score ', 'value' => ' 82/100 '],
            ['reference' => 'REF1', 'feature' => 'Label', 'value' => 'Organic'],
            ['product_id' => 12, 'feature' => 'Label', 'value' => ''],
        ])->rows;

        self::assertSame(['by' => 'ean13', 'key' => '3760001234567', 'feature' => 'Score', 'values' => [['value' => '82/100', 'custom' => false, 'translations' => []]]], $rows[0]);
        self::assertSame('reference', $rows[1]['by']);
        self::assertSame(['by' => 'product_id', 'key' => '12', 'feature' => 'Label', 'values' => []], $rows[2]);
    }

    public function testFromArray_ValuesList_KeepsSeveralAndCustomValues(): void
    {
        $rows = FeatureRows::fromArray([
            ['product_id' => 3, 'feature' => 'Skin type', 'values' => [
                ['value' => 'Dry'],
                ['value' => ' Sèche ', 'custom' => true, 'translations' => ['en' => ' Dry skin ']],
            ]],
            ['product_id' => 4, 'feature' => 'Skin type', 'values' => []],
        ])->rows;

        self::assertSame([
            ['value' => 'Dry', 'custom' => false, 'translations' => []],
            ['value' => 'Sèche', 'custom' => true, 'translations' => ['en' => 'Dry skin']],
        ], $rows[0]['values']);
        self::assertSame([], $rows[1]['values']);
    }

    public function testDisplayAndSameValues_IgnoreOrderButNotCustomFlag(): void
    {
        $a = [['value' => 'Dry', 'custom' => false, 'translations' => []], ['value' => 'Oily', 'custom' => false, 'translations' => []]];
        $b = [['value' => 'Oily', 'custom' => false, 'translations' => []], ['value' => 'Dry', 'custom' => false, 'translations' => []]];
        $custom = [['value' => 'Dry', 'custom' => true, 'translations' => []], ['value' => 'Oily', 'custom' => false, 'translations' => []]];

        self::assertTrue(FeatureRows::sameValues($a, $b));
        self::assertFalse(FeatureRows::sameValues($a, $custom));
        self::assertFalse(FeatureRows::sameValues([], $a));
        self::assertSame('Dry (custom) | Oily', FeatureRows::display($custom));
    }

    /**
     * @dataProvider invalidRows
     *
     * @param list<mixed> $rows
     */
    public function testFromArray_InvalidRows_Throws(array $rows): void
    {
        $this->expectException(InvalidArgumentsException::class);
        FeatureRows::fromArray($rows);
    }

    /**
     * @return array<string, array{list<mixed>}>
     */
    public static function invalidRows(): array
    {
        return [
            'no row' => [[]],
            'not an object' => [['REF1']],
            'no product key' => [[['feature' => 'Label', 'value' => 'Vegan']]],
            'two product keys' => [[['reference' => 'R', 'ean13' => '3760001234567', 'feature' => 'Label', 'value' => 'Vegan']]],
            'bad ean' => [[['ean13' => '12AB', 'feature' => 'Label', 'value' => 'Vegan']]],
            'zero id' => [[['product_id' => 0, 'feature' => 'Label', 'value' => 'Vegan']]],
            'former camelCase key' => [[['productId' => 3, 'feature' => 'Label', 'value' => 'Vegan']]],
            'no feature' => [[['reference' => 'R', 'value' => 'Vegan']]],
            'no value' => [[['reference' => 'R', 'feature' => 'Label']]],
            'null value' => [[['reference' => 'R', 'feature' => 'Label', 'value' => null]]],
            'blank value' => [[['reference' => 'R', 'feature' => 'Label', 'value' => '   ']]],
            'value and values' => [[['reference' => 'R', 'feature' => 'Label', 'value' => 'A', 'values' => []]]],
            'blank entry in values' => [[['reference' => 'R', 'feature' => 'Label', 'values' => [['value' => ' ']]]]],
            'translations of a shared value' => [[['reference' => 'R', 'feature' => 'Label', 'values' => [['value' => 'A', 'translations' => ['en' => 'A']]]]]],
            'forbidden character' => [[['reference' => 'R', 'feature' => 'Label', 'value' => '< 5']]],
            'too many rows' => [array_fill(0, FeatureRows::MAX_ROWS + 1, ['reference' => 'R', 'feature' => 'Label', 'value' => 'Vegan'])],
        ];
    }
}
