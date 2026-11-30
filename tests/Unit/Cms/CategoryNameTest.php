<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Cms;

use Mintfull\MintyMcpServer\Cms\CategoryName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CategoryNameTest extends TestCase
{
    #[DataProvider('names')]
    public function testStored_Name_MatchesTheCore(string $name, string $expected): void
    {
        self::assertSame($expected, CategoryName::stored($name));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'one digit' => ['1. Aide', '01. Aide'],
            'nine' => ['9. Aide', '09. Aide'],
            'already padded' => ['01. Aide', '01. Aide'],
            'two digits' => ['12. Aide', '12. Aide'],
            'zero' => ['0. Aide', '0. Aide'],
            'no number' => ['Aide', 'Aide'],
            'digit without dot' => ['1 Aide', '1 Aide'],
            'number further on' => ['Aide 1. bis', 'Aide 1. bis'],
        ];
    }

    public function testSame_NumberedNameAgainstStored_IsTrue(): void
    {
        self::assertTrue(CategoryName::same('01. Aide', '1. aide'));
    }

    public function testSame_AccentedCase_IsTrue(): void
    {
        self::assertTrue(CategoryName::same('Éditions', 'éditions'));
    }

    public function testSame_OtherName_IsFalse(): void
    {
        self::assertFalse(CategoryName::same('01. Aide', '2. Aide'));
    }
}
