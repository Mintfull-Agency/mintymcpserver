<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog\Images;

use Mintfull\MintyMcpServer\Catalog\Images\PhotoFolders;
use Mintfull\MintyMcpServer\Catalog\Images\PhotoTargets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhotoFoldersTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function names(): iterable
    {
        yield 'product folder' => ['EGM030N/EGM030N-1.png', ['egm030n', 'egm030n-1']];
        yield 'combination sub-folder first' => ['MINISAC26/MINISAC26-RG/face.jpg', ['minisac26-rg', 'minisac26', 'face']];
        yield 'file name only' => ['NEW 2026/MINI02_01.jpg', ['new 2026', 'mini02_01', 'mini02']];
        yield 'several separators' => ['3760123456789-front-2.jpg', ['3760123456789-front-2', '3760123456789-front', '3760123456789']];
        yield 'too short keys dropped' => ['A/12.jpg', []];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('names')]
    public function testCandidates_Name_MostSpecificFirst(string $name, array $expected): void
    {
        self::assertSame($expected, PhotoFolders::candidates($name));
    }

    public function testResolve_FolderNamesProduct_TakesItBeforeTheFileName(): void
    {
        $targets = ['egm030n' => [['product' => 30, 'combination' => 0]], 'egm007n' => [['product' => 7, 'combination' => 0]]];

        // A visual shared with EGM007N, filed under EGM030N.
        self::assertSame(
            [1 => ['product' => 30, 'combination' => 0, 'key' => 'egm030n']],
            PhotoFolders::resolve([1 => 'EGM030N/EGM007N-3.png'], $targets)
        );
    }

    public function testResolve_CombinationFolder_GivesTheCombination(): void
    {
        $targets = ['minisac26-rg' => [['product' => 5, 'combination' => 51]]];

        self::assertSame(
            [1 => ['product' => 5, 'combination' => 51, 'key' => 'minisac26-rg']],
            PhotoFolders::resolve([1 => 'MINISAC26/MINISAC26-RG/face.jpg'], $targets)
        );
    }

    public function testResolve_ProductAndItsCombinationShareTheKey_GivesTheProduct(): void
    {
        $targets = ['mini02' => [['product' => 2, 'combination' => 0], ['product' => 2, 'combination' => 21]]];

        self::assertSame(['product' => 2, 'combination' => 0, 'key' => 'mini02'], PhotoFolders::resolve([1 => 'MINI02_01.jpg'], $targets)[1]);
    }

    public function testResolve_KeyOfSeveralProducts_FallsBackOrFails(): void
    {
        $targets = ['shared' => [['product' => 1, 'combination' => 0], ['product' => 2, 'combination' => 0]], 'mini02' => [['product' => 2, 'combination' => 0]]];

        $resolved = PhotoFolders::resolve([1 => 'SHARED/MINI02_01.jpg', 2 => 'SHARED/face.jpg'], $targets);

        self::assertSame(2, $resolved[1]['product'] ?? null);
        self::assertSame('"shared" names several products', $resolved[2]['error'] ?? null);
    }

    public function testResolve_SubFolderNamingAnotherProduct_StaysOnTheParentProductWithANote(): void
    {
        // "ROUGE" happens to be the reference of product 9; the photo is filed under MINI02.
        $targets = ['mini02' => [['product' => 2, 'combination' => 0]], 'rouge' => [['product' => 9, 'combination' => 0]]];

        $resolved = PhotoFolders::resolve([1 => 'MINI02/ROUGE/01.jpg'], $targets)[1];

        self::assertSame(2, $resolved['product'] ?? null);
        self::assertSame(0, $resolved['combination'] ?? null);
        self::assertSame('mini02', $resolved['key'] ?? null);
        self::assertStringContainsString('"rouge" names another product than its folder "mini02"', $resolved['note'] ?? '');
    }

    public function testResolve_SubFolderShared_TakesTheCombinationOfTheParentProduct(): void
    {
        // "ROUGE" is the reference of product 9 and of combination 21 of product 2.
        $targets = [
            'mini02' => [['product' => 2, 'combination' => 0]],
            'rouge' => [['product' => 9, 'combination' => 0], ['product' => 2, 'combination' => 21]],
        ];

        self::assertSame(
            ['product' => 2, 'combination' => 21, 'key' => 'rouge'],
            PhotoFolders::resolve([1 => 'MINI02/ROUGE/01.jpg'], $targets)[1]
        );
    }

    public function testResolve_UnknownParentFolder_LetsTheSubFolderName(): void
    {
        $targets = ['minisac26-rg' => [['product' => 5, 'combination' => 51]]];

        self::assertSame(
            ['product' => 5, 'combination' => 51, 'key' => 'minisac26-rg'],
            PhotoFolders::resolve([1 => 'Shoot 2026/MINISAC26-RG/face.jpg'], $targets)[1]
        );
    }

    public function testResolve_NothingKnown_Fails(): void
    {
        self::assertArrayHasKey('error', PhotoFolders::resolve([1 => 'Shoot/face.jpg'], [])[1]);
    }

    public function testLegend_NameAndValues_CleanAndCut(): void
    {
        self::assertSame('Rouge à lèvres Carmin', PhotoTargets::legend('Rouge à lèvres', 'Carmin'));
        self::assertSame('Crème a b', PhotoTargets::legend('Crème <a>', '{b}'));
        self::assertSame(128, mb_strlen(PhotoTargets::legend(str_repeat('é', 200), '')));
    }
}
