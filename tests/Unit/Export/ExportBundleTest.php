<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Export;

use Mintfull\MintyMcpServer\Export\ExportBundle;
use Mintfull\MintyMcpServer\Export\OrderDocuments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportBundleTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsafePaths(): iterable
    {
        yield 'parent folder' => ['../../etc/passwd', 'etc/passwd'];
        yield 'absolute path' => ['/tmp/a.pdf', 'tmp/a.pdf'];
        yield 'backslashes' => ['A\\..\\b.pdf', 'A/b.pdf'];
        yield 'reserved characters' => ['ORD:1/in*voice?.pdf', 'ORD-1/in-voice-.pdf'];
        yield 'hash and percent' => ['invoice-#FA%01.pdf', 'invoice-FA-01.pdf'];
        yield 'control characters' => ["a\x00b\n.pdf", 'a-b-.pdf'];
        yield 'nothing left' => ['../..', 'file'];
    }

    #[DataProvider('unsafePaths')]
    public function testAdd_UnsafePath_StaysInsideTheArchive(string $path, string $expected): void
    {
        $bundle = new ExportBundle();

        self::assertSame($expected, $bundle->add($path, 'x'));
    }

    public function testAdd_SameName_GetsANumberedSuffix(): void
    {
        $bundle = new ExportBundle();

        self::assertSame('A/invoice.pdf', $bundle->add('A/invoice.pdf', '1'));
        self::assertSame('A/invoice-2.pdf', $bundle->add('A/invoice.pdf', '2'));
        self::assertSame('A/invoice-3.pdf', $bundle->add('A/invoice.pdf', '3'));
        self::assertSame('A/notes', $bundle->add('A/notes', '4'));
        self::assertSame('A/notes-2', $bundle->add('A/notes', '5'));
        self::assertSame(5, $bundle->bytes());
    }

    public function testOrderDocuments_FileTooHeavy_IsListedAsMissingWithItsSource(): void
    {
        $bundle = new ExportBundle();
        $documents = (new OrderDocuments($bundle, 7, 'XKBKNABJK', 'XKBKNABJK-7'))->from('printmodule');

        self::assertFalse($documents->addFile('big.zip', str_repeat('x', ExportBundle::MAX_FILE_BYTES + 1)));
        self::assertTrue($documents->addFile('line-3/print.zip', 'ok'));

        $summary = $documents->summary();
        self::assertSame([['name' => 'line-3/print.zip', 'source' => 'printmodule']], $summary['files']);
        self::assertSame('big.zip', $summary['missing'][0]['document']);
        self::assertSame('printmodule', $summary['missing'][0]['source']);
        self::assertSame(['XKBKNABJK-7/line-3/print.zip'], array_keys($bundle->files()));
    }

    public function testOrderDocuments_AddLink_OnlyKeepsHttpLinks(): void
    {
        $documents = new OrderDocuments(new ExportBundle(), 7, 'R', 'R-7');

        self::assertTrue($documents->addLink('Print files', 'https://cdn.example.com/file.zip?sig=1'));
        self::assertFalse($documents->addLink('Script', 'javascript:alert(1)'));
        self::assertFalse($documents->addLink('Local', 'file:///etc/passwd'));

        self::assertCount(1, $documents->summary()['links']);
    }
}
