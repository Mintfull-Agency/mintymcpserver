<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductTexts;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProductTextsTest extends TestCase
{
    public function testFromArray_ValidFields_MapsToColumnsAndTrims(): void
    {
        $texts = ProductTexts::fromArray([
            'name' => ' Cleansing balm ',
            'summary' => '<p>A 3-in-1 balm</p>',
            'link_rewrite' => 'cleansing-balm-125-ml',
            'meta_description' => '',
        ]);

        self::assertSame([
            'name' => 'Cleansing balm',
            'description_short' => '<p>A 3-in-1 balm</p>',
            'link_rewrite' => 'cleansing-balm-125-ml',
            'meta_description' => '',
        ], $texts->columns);
    }

    public function testFromArray_MetaTitleOf128Characters_IsAccepted(): void
    {
        self::assertSame(['meta_title' => str_repeat('a', 128)], ProductTexts::fromArray(['meta_title' => str_repeat('a', 128)])->columns);
    }

    public function testFromArray_NoField_IsEmpty(): void
    {
        self::assertTrue(ProductTexts::fromArray([])->isEmpty());
    }

    public function testFieldName_Column_ReturnsInputName(): void
    {
        self::assertSame('summary', ProductTexts::fieldName('description_short'));
        self::assertSame('meta_title', ProductTexts::fieldName('meta_title'));
    }

    public function testSummaryLength_CountsTextWithoutTagsNorLineBreaks(): void
    {
        self::assertSame(9, ProductTexts::summaryLength("<p>Très <b>doux</b></p>\r\n"));
    }

    public function testAssertSummaryLength_AboveTheShopLimit_Throws(): void
    {
        ProductTexts::assertSummaryLength('<p>' . str_repeat('a', 10) . '</p>', 10);
        ProductTexts::assertSummaryLength(str_repeat('a', 800), 0);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('11 characters of text, the shop allows 10');
        ProductTexts::assertSummaryLength('<p>' . str_repeat('a', 11) . '</p>', 10);
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('invalidTexts')]
    public function testFromArray_InvalidField_Throws(array $fields): void
    {
        $this->expectException(InvalidArgumentsException::class);
        ProductTexts::fromArray($fields);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidTexts(): array
    {
        return [
            'unknown field' => [['title' => 'Balm']],
            'not a text' => [['name' => 12]],
            'empty name' => [['name' => '  ']],
            'forbidden character in name' => [['name' => 'Balm #1']],
            'forbidden character in meta' => [['meta_title' => 'A < B']],
            'bad url' => [['link_rewrite' => 'Baume & co']],
            'empty url' => [['link_rewrite' => '']],
            'name too long' => [['name' => str_repeat('a', 129)]],
            'meta title too long' => [['meta_title' => str_repeat('a', 129)]],
        ];
    }
}
