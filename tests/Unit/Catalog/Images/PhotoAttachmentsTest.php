<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog\Images;

use Mintfull\MintyMcpServer\Catalog\Images\PhotoAttachments;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhotoAttachmentsTest extends TestCase
{
    public function testParse_FullEntry_MapsSnakeCaseArgumentsAndLanguages(): void
    {
        $entries = PhotoAttachments::parse([[
            'dropped_image_id' => 4,
            'product_id' => '12',
            'cover' => true,
            'combination_ids' => [7, '8', 7],
            'legends' => [['language' => 'fr', 'text' => ' Rouge Carmin '], ['language' => 'EN', 'text' => 'Carmine red']],
        ]], self::languages());

        self::assertSame([[
            'dropped_image_id' => 4,
            'product_id' => 12,
            'cover' => true,
            'legends' => [1 => 'Rouge Carmin', 2 => 'Carmine red'],
            'combination_ids' => [7, 8],
        ]], $entries);
    }

    public function testParse_MinimalEntry_NoCoverNoLegendNoCombination(): void
    {
        $entries = PhotoAttachments::parse([['dropped_image_id' => 1, 'product_id' => 2]], self::languages());

        self::assertFalse($entries[0]['cover']);
        self::assertSame([], $entries[0]['legends']);
        self::assertSame([], $entries[0]['combination_ids']);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalid(): iterable
    {
        $eleven = array_fill(0, 11, ['dropped_image_id' => 1, 'product_id' => 1]);

        yield 'none' => [[], 'Give 1 to 10 photos per call.'];
        yield 'not a list' => ['photo.jpg', 'Give 1 to 10 photos per call.'];
        yield 'more than ten' => [$eleven, 'Give 1 to 10 photos per call.'];
        yield 'no product' => [[['dropped_image_id' => 1]], 'attachments[0]: give a dropped_image_id and a product_id.'];
        yield 'old camelCase names' => [[['droppedImageId' => 1, 'productId' => 2]], 'attachments[0]: give a dropped_image_id and a product_id.'];
        yield 'same photo twice on a product' => [
            [['dropped_image_id' => 1, 'product_id' => 2], ['dropped_image_id' => 1, 'product_id' => 2]],
            'Photo 1 is given twice for product 2.',
        ];
        yield 'two covers' => [
            [['dropped_image_id' => 1, 'product_id' => 2, 'cover' => true], ['dropped_image_id' => 3, 'product_id' => 2, 'cover' => true]],
            'Product 2: only one photo can be the cover.',
        ];
        yield 'combination not a list' => [[['dropped_image_id' => 1, 'product_id' => 2, 'combination_ids' => 5]], 'attachments[0].combination_ids takes a list of ids.'];
        yield 'combination zero' => [[['dropped_image_id' => 1, 'product_id' => 2, 'combination_ids' => [0]]], 'attachments[0].combination_ids takes positive ids.'];
        yield 'legend without language' => [[['dropped_image_id' => 1, 'product_id' => 2, 'legends' => [['text' => 'x']]]], 'attachments[0].legends: give each text with its language ISO code (e.g. "fr").'];
        yield 'legend too long' => [
            [['dropped_image_id' => 1, 'product_id' => 2, 'legends' => [['language' => 'fr', 'text' => str_repeat('a', 129)]]]],
            'attachments[0]: the alternative text takes at most 128 characters, without < > = { }.',
        ];
        yield 'legend with a tag' => [
            [['dropped_image_id' => 1, 'product_id' => 2, 'legends' => [['language' => 'fr', 'text' => '<b>Rouge</b>']]]],
            'attachments[0]: the alternative text takes at most 128 characters, without < > = { }.',
        ];
    }

    #[DataProvider('invalid')]
    public function testParse_InvalidAttachments_IsRefusedBeforeAnyWrite(mixed $attachments, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        PhotoAttachments::parse($attachments, self::languages());
    }

    public function testParse_UnknownLanguage_PassesTheResolverRefusal(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Unknown or inactive language "de". Available: fr, en.');

        PhotoAttachments::parse([['dropped_image_id' => 1, 'product_id' => 2, 'legends' => [['language' => 'de', 'text' => 'Rot']]]], self::languages());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function legends(): iterable
    {
        yield 'plain' => ['Rouge à lèvres Carmin', true];
        yield 'equal sign, refused before PrestaShop 9.1' => ['Taille = 38', false];
        yield 'empty' => ['', true];
        yield 'braces' => ['Rouge {x}', false];
        yield '128 characters' => [str_repeat('é', 128), true];
        yield '129 characters' => [str_repeat('é', 129), false];
    }

    #[DataProvider('legends')]
    public function testIsLegend_Text_FollowsTheImageLegendRule(string $text, bool $expected): void
    {
        self::assertSame($expected, PhotoAttachments::isLegend($text));
    }

    /**
     * @return \Closure(string): int
     */
    private static function languages(): \Closure
    {
        return static function (string $iso): int {
            $ids = ['fr' => 1, 'en' => 2];
            if (!isset($ids[strtolower($iso)])) {
                throw new InvalidArgumentsException(sprintf('Unknown or inactive language "%s". Available: fr, en.', $iso));
            }

            return $ids[strtolower($iso)];
        };
    }
}
