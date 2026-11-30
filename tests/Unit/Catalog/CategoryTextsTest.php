<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\CategoryTexts;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CategoryTextsTest extends TestCase
{
    public function testFromArray_ValidFields_MapsToColumnsAndTrims(): void
    {
        $texts = CategoryTexts::fromArray([
            'name' => ' Face care ',
            'description' => '<p>Creams & serums</p>',
            'additional_description' => '<p>How to choose</p>',
            'link_rewrite' => 'face-care',
            'meta_description' => '',
        ]);

        self::assertSame([
            'name' => 'Face care',
            'description' => '<p>Creams & serums</p>',
            'additional_description' => '<p>How to choose</p>',
            'link_rewrite' => 'face-care',
            'meta_description' => '',
        ], $texts->columns);
    }

    public function testFromArray_CatalogNameCharacters_AreAccepted(): void
    {
        // isCatalogName only refuses < > { }: a category may be called "Soins #1 ; visage = top".
        self::assertSame('Soins #1 ; visage = top', CategoryTexts::fromArray(['name' => 'Soins #1 ; visage = top'])->columns['name']);
    }

    public function testFromArray_NoField_IsEmpty(): void
    {
        self::assertTrue(CategoryTexts::fromArray([])->isEmpty());
    }

    public function testFieldName_Column_ReturnsInputName(): void
    {
        self::assertSame('additional_description', CategoryTexts::fieldName('additional_description'));
        self::assertSame('meta_title', CategoryTexts::fieldName('meta_title'));
    }

    public function testMissingForNewRow_RequiredFieldsAbsent_AreNamed(): void
    {
        self::assertSame(['link_rewrite'], CategoryTexts::missingForNewRow(['name' => 'Face']));
        self::assertSame([], CategoryTexts::missingForNewRow(['name' => 'Face', 'link_rewrite' => 'face', 'meta_title' => '']));
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('invalidTexts')]
    public function testFromArray_InvalidField_Throws(array $fields): void
    {
        $this->expectException(InvalidArgumentsException::class);
        CategoryTexts::fromArray($fields);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidTexts(): array
    {
        return [
            'unknown field' => [['title' => 'Face care']],
            'product field' => [['summary' => 'Face care']],
            'not a text' => [['name' => 12]],
            'empty name' => [['name' => '  ']],
            'forbidden character in name' => [['name' => 'Face <care>']],
            'forbidden character in meta' => [['meta_description' => 'A {B}']],
            'empty url' => [['link_rewrite' => '']],
            'name too long' => [['name' => str_repeat('a', 129)]],
            'meta title too long' => [['meta_title' => str_repeat('a', 256)]],
        ];
    }
}
