<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\ShopAdmin\CacheClearer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CacheClearerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/mms-cache-' . bin2hex(random_bytes(4));
        foreach (['prod/admin/Container.php', 'prod/front/Container.php', 'prod/admin-api/Container.php', 'prod/FrontContainer.php',
            'prod/modules/list.cache', 'prod/smarty/compile/page.php', 'prod/class_index.php', 'dev/admin/Container.php', 'dev/FrontContainer.php'] as $file) {
            $path = $this->root . '/' . $file;
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, '<?php');
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testRemoveSymfonyCaches_LockedApplications_RemovesTheirFoldersButKeepsSmartyAndTheClassIndex(): void
    {
        $clearer = new CacheClearer($this->createStub(ModuleLogger::class));

        $clearer->removeSymfonyCaches($this->root, [['prod', 'admin'], ['prod', 'front']]);

        // Only the locked applications lose their kernel cache: admin-api was being cleared by another process.
        self::assertDirectoryDoesNotExist($this->root . '/prod/admin');
        self::assertDirectoryDoesNotExist($this->root . '/prod/front');
        self::assertDirectoryExists($this->root . '/prod/admin-api');
        // Legacy entries that depend on the enabled modules go.
        self::assertFileDoesNotExist($this->root . '/prod/FrontContainer.php');
        self::assertDirectoryDoesNotExist($this->root . '/prod/modules');
        // Rebuilt just before and read by running pages: kept, unlike Tools::clearSf2Cache() which removed the whole folder.
        self::assertFileExists($this->root . '/prod/smarty/compile/page.php');
        self::assertFileExists($this->root . '/prod/class_index.php');
        // An environment with no lock taken is left alone.
        self::assertFileExists($this->root . '/dev/admin/Container.php');
        self::assertFileExists($this->root . '/dev/FrontContainer.php');
    }
}
