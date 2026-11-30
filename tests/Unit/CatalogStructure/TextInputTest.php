<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\TextInput;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\Attributes\DataProvider;

final class TextInputTest extends CatalogStructureTestCase
{
    /**
     * @param array<int, string> $values
     * @param array<int, string> $expected
     */
    #[DataProvider('missingLanguages')]
    public function testFillMissing_EmptyOrMissingLanguages_TakeTheDefaultText(array $values, array $expected): void
    {
        self::assertSame($expected, TextInput::fillMissing($values, [1, 2, 3], 1));
    }

    /**
     * @return array<string, array{array<int, string>, array<int, string>}>
     */
    public static function missingLanguages(): array
    {
        return [
            'default given' => [[1 => 'Taille', 2 => 'Size'], [1 => 'Taille', 2 => 'Size', 3 => 'Taille']],
            'default missing' => [[2 => 'Size'], [2 => 'Size', 1 => 'Size', 3 => 'Size']],
            'blank language' => [[1 => 'Taille', 2 => ' '], [1 => 'Taille', 2 => 'Taille', 3 => 'Taille']],
            'nothing given' => [[], []],
        ];
    }

    public function testForUpdate_PlainString_ChangesTheLanguageGivenOnly(): void
    {
        self::assertSame([2 => 'Size'], $this->texts()->forUpdate(new Args(['name' => 'Size']), 'name', $this->context(), 2));
    }

    public function testForUpdate_Absent_IsNull(): void
    {
        self::assertNull($this->texts()->forUpdate(new Args([]), 'name', $this->context(), 1));
    }

    public function testForCreation_TooLong_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('cannot exceed 5 characters');

        $this->texts()->forCreation(new Args(['name' => ['en' => 'Too long']]), 'name', $this->context(), 5);
    }

    public function testAssertPlain_Tags_AreRefusedWithTheLanguage(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('meta_title (en) is plain text');

        $this->texts()->assertPlain([1 => 'Acme', 2 => 'Acme <script>'], 'meta_title', 1);
    }
}
