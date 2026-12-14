<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\RootFiles;
use PHPUnit\Framework\TestCase;

final class RootFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mms-seo-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->root . '/*') ?: [], glob($this->root . '/.*') ?: []) as $file) {
            if (is_file($file) || is_link($file)) {
                unlink($file);
            }
        }
        rmdir($this->root);
        if (is_file($this->root . '.target')) {
            unlink($this->root . '.target');
        }
    }

    public function testRead_MissingFile_ReturnsNull(): void
    {
        self::assertNull((new RootFiles($this->root))->read(RootFiles::ROBOTS));
    }

    public function testRead_FileWithByteOrderMark_DropsIt(): void
    {
        file_put_contents($this->root . '/robots.txt', "\xEF\xBB\xBFUser-agent: *\n");

        $file = (new RootFiles($this->root))->read(RootFiles::ROBOTS);

        self::assertSame("User-agent: *\n", $file['content'] ?? null);
        self::assertSame(17, $file['size'] ?? null);
        self::assertFalse($file['truncated'] ?? true);
    }

    public function testWrite_NewContent_ReplacesTheFileWithoutLeftovers(): void
    {
        $files = new RootFiles($this->root);
        file_put_contents($this->root . '/llms.txt', 'old');

        $files->write(RootFiles::LLMS, "# Shop\n");

        self::assertSame("# Shop\n", file_get_contents($this->root . '/llms.txt'));
        self::assertSame(['llms.txt'], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])));
    }

    public function testWrite_SymbolicLink_IsWrittenThroughAndStaysALink(): void
    {
        $target = $this->root . '.target';
        file_put_contents($target, 'old');
        symlink($target, $this->root . '/llms.txt');

        (new RootFiles($this->root))->write(RootFiles::LLMS, "# Shop\n");

        self::assertTrue(is_link($this->root . '/llms.txt'));
        self::assertSame("# Shop\n", file_get_contents($target));
    }

    public function testWrite_ExistingFile_KeepsItsRights(): void
    {
        file_put_contents($this->root . '/robots.txt', 'old');
        chmod($this->root . '/robots.txt', 0664);

        (new RootFiles($this->root))->write(RootFiles::ROBOTS, "User-agent: *\n");

        clearstatcache();
        self::assertSame(0664, fileperms($this->root . '/robots.txt') & 0777);
    }

    public function testPath_OtherFile_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new RootFiles($this->root))->path('../config/parameters.php');
    }
}
