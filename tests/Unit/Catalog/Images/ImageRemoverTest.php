<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog\Images;

use Mintfull\MintyMcpServer\Catalog\Images\ImageRemover;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

/**
 * Image 12 of product 7, with its thumbnails, next to image 123.
 */
final class ImageRemoverTest extends TestCase
{
    private string $directory;
    private \Db $db;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mmcp-images-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/1/2/3', 0775, true);
        foreach (['/1/2/12-home_default.jpg', '/1/2/12-home_default.webp', '/1/2/index.php', '/1/2/3/123.jpg'] as $file) {
            file_put_contents($this->directory . $file, 'x');
        }
        $this->db = new \Db();
        $this->db->value = false;
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testFinish_CoreDeletedTheImage_DoesNothingMore(): void
    {
        self::assertTrue($this->remover()->finish(12, 7, static fn (): bool => true));
        self::assertSame([], $this->db->queries);
        self::assertFileExists($this->directory . '/1/2/12-home_default.jpg');
    }

    public function testFinish_OriginalMissing_DeletesTheThumbnailsAndRenumbers(): void
    {
        self::assertTrue($this->remover()->finish(12, 7, static fn (): bool => false));

        // The folder holds the one of image 123: it stays, with its index.php.
        self::assertSame(['3', 'index.php'], array_values(array_diff((array) scandir($this->directory . '/1/2'), ['.', '..'])));
        self::assertFileExists($this->directory . '/1/2/3/123.jpg');
        self::assertStringContainsString('WHERE `id_product` = 7 ORDER BY `position`', (string) end($this->db->queries));
    }

    public function testFinish_FolderOfNoOtherImage_IsDeletedWithItsIndex(): void
    {
        file_put_contents($this->directory . '/1/2/3/index.php', 'x');
        file_put_contents($this->directory . '/1/2/3/fileType', 'x');

        self::assertTrue($this->remover()->finish(123, 7, static fn (): bool => false));

        self::assertDirectoryDoesNotExist($this->directory . '/1/2/3');
        self::assertFileExists($this->directory . '/1/2/index.php');
    }

    public function testFinish_CoreCrashedOnceTheRowsWereGone_DeletesTheFilesAndLogs(): void
    {
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('warning');

        self::assertTrue($this->remover($logger)->finish(12, 7, static fn (): bool => throw new \Error('get() on null')));
        self::assertFileDoesNotExist($this->directory . '/1/2/12-home_default.webp');
    }

    public function testFinish_ImageStillThere_FailsAndKeepsTheFiles(): void
    {
        $this->db->value = '12';

        self::assertFalse($this->remover()->finish(12, 7, static fn (): bool => false));
        self::assertFileExists($this->directory . '/1/2/12-home_default.jpg');
    }

    public function testFinish_CrashBeforeTheRowsWereDeleted_GoesThrough(): void
    {
        $this->db->value = '12';

        $this->expectException(\Error::class);
        $this->remover()->finish(12, 7, static fn (): bool => throw new \Error('database'));
    }

    public function testRemoveImages_RowsAlreadyGone_DeletesTheFilesLeft(): void
    {
        self::assertTrue($this->remover()->removeImages(7, [12, 123]));

        self::assertFileDoesNotExist($this->directory . '/1/2/12-home_default.jpg');
        self::assertDirectoryDoesNotExist($this->directory . '/1/2/3');
    }

    public function testImagesOf_ReadsTheIds(): void
    {
        $this->db->rows = [['id_image' => '12'], ['id_image' => '123']];

        self::assertSame([12, 123], $this->remover()->imagesOf(7));
    }

    private function remover(?ModuleLogger $logger = null): ImageRemover
    {
        return new ImageRemover($this->db, $logger ?? $this->createStub(ModuleLogger::class), $this->directory);
    }
}
