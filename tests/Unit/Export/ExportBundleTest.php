<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Export;

use Mintfull\MintyMcpServer\Export\ExportBundle;
use Mintfull\MintyMcpServer\Export\OrderDocuments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportBundleTest extends TestCase
{
    private string $staging;
    private ExportBundle $bundle;

    protected function setUp(): void
    {
        $this->staging = sys_get_temp_dir() . '/mintymcpserver-bundle-test-' . bin2hex(random_bytes(4)) . '/';
        $this->bundle = new ExportBundle($this->staging);
    }

    protected function tearDown(): void
    {
        $this->bundle->discard();
    }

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
        self::assertSame($expected, $this->bundle->add($path, 'x'));
    }

    public function testAdd_SameName_GetsANumberedSuffix(): void
    {
        self::assertSame('A/invoice.pdf', $this->bundle->add('A/invoice.pdf', '1'));
        self::assertSame('A/invoice-2.pdf', $this->bundle->add('A/invoice.pdf', '2'));
        self::assertSame('A/invoice-3.pdf', $this->bundle->add('A/invoice.pdf', '3'));
        self::assertSame('A/notes', $this->bundle->add('A/notes', '4'));
        self::assertSame('A/notes-2', $this->bundle->add('A/notes', '5'));
        self::assertSame(5, $this->bundle->bytes());
    }

    public function testAdd_Contents_AreWrittenToTheStagingFolderNotKept(): void
    {
        $this->bundle->add('A/invoice.pdf', '%PDF-1.4');
        $this->bundle->add('A/invoice.pdf', '%PDF-1.7');

        $files = $this->bundle->files();
        self::assertSame(['A/invoice.pdf', 'A/invoice-2.pdf'], array_keys($files));
        foreach ($files as $staged) {
            self::assertStringStartsWith($this->staging, $staged);
        }
        self::assertSame('%PDF-1.7', file_get_contents($files['A/invoice-2.pdf']));
    }

    public function testAddFromFile_CopiesTheFileWithItsSize(): void
    {
        $source = tempnam(sys_get_temp_dir(), 'mmcp');
        file_put_contents($source, str_repeat('x', 1000));

        try {
            self::assertSame('A/print.zip', $this->bundle->addFromFile('A/print.zip', $source));
        } finally {
            unlink($source);
        }

        self::assertSame(1000, $this->bundle->bytes());
        self::assertSame(1000, filesize($this->bundle->files()['A/print.zip']));
    }

    public function testDiscard_RemovesTheStagingFolder(): void
    {
        $this->bundle->add('A/invoice.pdf', '%PDF');

        $this->bundle->discard();

        self::assertDirectoryDoesNotExist($this->staging);
        self::assertTrue($this->bundle->isEmpty());
    }

    public function testOrderDocuments_FileTooHeavy_IsListedAsMissingWithItsSource(): void
    {
        $documents = (new OrderDocuments($this->bundle, 7, 'XKBKNABJK', 'XKBKNABJK-7'))->from('printmodule');

        self::assertFalse($documents->addFile('big.zip', str_repeat('x', ExportBundle::MAX_FILE_BYTES + 1)));
        self::assertTrue($documents->addFile('line-3/print.zip', 'ok'));

        $summary = $documents->summary();
        self::assertSame([['name' => 'line-3/print.zip', 'source' => 'printmodule']], $summary['files']);
        self::assertSame('big.zip', $summary['missing'][0]['document']);
        self::assertSame('printmodule', $summary['missing'][0]['source']);
        self::assertSame(['XKBKNABJK-7/line-3/print.zip'], array_keys($this->bundle->files()));
    }

    public function testOrderDocuments_AddFileFromPath_UnreadableSource_IsListedAsMissing(): void
    {
        $documents = (new OrderDocuments($this->bundle, 7, 'R', 'R-7'))->from('printmodule');

        self::assertFalse($documents->addFileFromPath('print.zip', $this->staging . 'nowhere.zip'));

        $summary = $documents->summary();
        self::assertSame([], $summary['files']);
        self::assertSame(['document' => 'print.zip', 'reason' => 'The file to add cannot be read.', 'source' => 'printmodule'], $summary['missing'][0]);
    }

    public function testOrderDocuments_AddLink_OnlyKeepsHttpLinks(): void
    {
        $documents = new OrderDocuments($this->bundle, 7, 'R', 'R-7');

        self::assertTrue($documents->addLink('Print files', 'https://cdn.example.com/file.zip?sig=1'));
        self::assertFalse($documents->addLink('Script', 'javascript:alert(1)'));
        self::assertFalse($documents->addLink('Local', 'file:///etc/passwd'));

        self::assertCount(1, $documents->summary()['links']);
    }
}
