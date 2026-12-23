<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\ShopAdmin\CacheClearer;
use Mintfull\MintyMcpServer\ShopAdmin\KernelCacheLock;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * The core of the unit tests has no CacheClearLocker, as PrestaShop 8.
     */
    public function testClearAll_PrestaShop8_RemovesTheKernelCacheUnderItsLockAtTheEndOfTheRequest(): void
    {
        $lockFile = $this->root . '/prod/AppKernelProdContainer.php.cache_clear.lock';
        file_put_contents($lockFile, '');
        $lock = $this->createMock(KernelCacheLock::class);
        $lock->method('isSupported')->willReturn(true);
        $lock->expects(self::once())->method('lock')->willReturn(true);
        $lock->expects(self::once())->method('unlock')->willReturnCallback(function () use ($lockFile): void {
            self::assertFileDoesNotExist($this->root . '/prod/FrontContainer.php', 'unlocked once the cache is removed');
            self::assertFileExists($lockFile, 'the waiting requests watch this file');
        });
        \Hook::$fired = [];

        $result = $this->clearer($lock, $tasks)->clearAll();

        self::assertContains('symfony', $result['steps']);
        self::assertStringContainsString('removed under the core lock', $result['through']);
        // Nothing goes while the request still runs on this cache.
        self::assertFileExists($this->root . '/prod/FrontContainer.php');
        self::assertCount(1, $tasks);

        $tasks[0]();

        self::assertDirectoryDoesNotExist($this->root . '/prod/modules');
        self::assertFileExists($this->root . '/prod/smarty/compile/page.php');
        self::assertFileExists($this->root . '/prod/class_index.php');
        self::assertFileExists($this->root . '/dev/FrontContainer.php');
        self::assertSame(['actionClearSf2Cache'], \Hook::$fired);
    }

    public function testRemoveKernelCache_CompiledContainer_StaysForTheRunningRequestsUntilTheNextClearing(): void
    {
        mkdir($this->root . '/prod/ContainerAbC12_x');
        file_put_contents($this->root . '/prod/ContainerAbC12_x/getRouterService.php', '<?php');
        file_put_contents($this->root . '/prod/AppKernelProdContainer.php', '<?php');
        $clearer = new CacheClearer($this->createStub(ModuleLogger::class));

        $clearer->removeKernelCache($this->root . '/prod');

        self::assertFileDoesNotExist($this->root . '/prod/AppKernelProdContainer.php');
        self::assertFileExists($this->root . '/prod/ContainerAbC12_x/getRouterService.php');
        // The marker Symfony itself looks for when it compiles another container.
        self::assertFileExists($this->root . '/prod/ContainerAbC12_x.legacy');

        $clearer->removeKernelCache($this->root . '/prod');

        self::assertDirectoryDoesNotExist($this->root . '/prod/ContainerAbC12_x');
        self::assertFileDoesNotExist($this->root . '/prod/ContainerAbC12_x.legacy');
    }

    public function testRemoveKernelCache_DoctrineProxies_StayForTheFrontContainer(): void
    {
        $proxy = $this->root . '/prod/doctrine/orm/Proxies/__CG__Entity.php';
        mkdir(dirname($proxy), 0777, true);
        file_put_contents($proxy, '<?php');

        (new CacheClearer($this->createStub(ModuleLogger::class)))->removeKernelCache($this->root . '/prod');

        self::assertFileExists($proxy);
        self::assertFileDoesNotExist($this->root . '/prod/FrontContainer.php');
    }

    /**
     * @return iterable<string, array{\Closure(CacheClearer, string): void}>
     */
    public static function removals(): iterable
    {
        yield 'PrestaShop 8 kernel' => [static fn (CacheClearer $clearer, string $root) => $clearer->removeKernelCache($root . '/prod')];
        yield 'PrestaShop 9 applications' => [static fn (CacheClearer $clearer, string $root) => $clearer->removeSymfonyCaches($root, [['prod', 'admin']])];
    }

    /**
     * @param \Closure(CacheClearer, string): void $remove
     */
    #[DataProvider('removals')]
    public function testRemove_EntryThatCannotBeDeleted_IsLoggedAndTheOthersStillGo(\Closure $remove): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('root can delete everything.');
        }
        // Before the others in alphabetical order; its file cannot be deleted from a read-only folder.
        $locked = $this->root . '/prod/AAA';
        mkdir($locked);
        file_put_contents($locked . '/file', '');
        chmod($locked, 0555);
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('not removed'), ['entry' => 'AAA']);

        try {
            $remove(new CacheClearer($logger), $this->root);
        } finally {
            // Symfony may have renamed the folder before it failed.
            foreach (glob($this->root . '/prod/{,.}*', GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $dir) {
                chmod($dir, 0777);
            }
        }

        self::assertFileDoesNotExist($this->root . '/prod/FrontContainer.php');
        self::assertDirectoryDoesNotExist($this->root . '/prod/modules');
    }

    public function testClearAll_TwiceInOneRequest_AnnouncesTheRemovalAlreadyPlanned(): void
    {
        $lock = $this->createMock(KernelCacheLock::class);
        $lock->method('isSupported')->willReturn(true);
        $lock->expects(self::exactly(2))->method('lock')->willReturn(true);

        $first = $this->clearer($lock, $tasks)->clearAll();
        // Another instance, as each tool has its own.
        $second = $this->clearer($lock, $otherTasks)->clearAll();

        self::assertSame($first, $second);
        self::assertCount(1, $tasks);
        self::assertSame([], $otherTasks);

        // Once done, the next clearing takes the lock again.
        $tasks[0]();
        $this->clearer($lock, $tasks)->clearAll();
        self::assertCount(1, $tasks);
        $tasks[0]();
    }

    public function testClearAll_KernelLockRefused_LeavesTheSymfonyCacheAndSaysWhy(): void
    {
        $lock = $this->createMock(KernelCacheLock::class);
        $lock->method('isSupported')->willReturn(true);
        $lock->method('lock')->willReturn(false);
        $lock->expects(self::never())->method('unlock');

        $result = $this->clearer($lock, $tasks)->clearAll();

        self::assertSame(['smarty', 'xml', 'media', 'class_index'], $result['steps']);
        self::assertStringContainsString('another process is clearing them, or their lock file', $result['through']);
        self::assertSame([], $tasks);
    }

    public function testClearAll_CoreWithoutAnyLock_RemovesTheCacheAndSaysItHasNone(): void
    {
        $lock = $this->createMock(KernelCacheLock::class);
        $lock->method('isSupported')->willReturn(false);
        $lock->expects(self::never())->method('lock');

        $result = $this->clearer($lock, $tasks)->clearAll();
        $tasks[0]();

        self::assertContains('symfony', $result['steps']);
        self::assertStringContainsString('without a lock', $result['through']);
        self::assertFileDoesNotExist($this->root . '/prod/FrontContainer.php');
    }

    /**
     * @param list<\Closure(): void>|null $tasks filled with what the clearer leaves for the end of the request
     */
    private function clearer(KernelCacheLock $lock, ?array &$tasks): CacheClearer
    {
        $tasks = [];

        return new CacheClearer(
            $this->createStub(ModuleLogger::class),
            $lock,
            static function (\Closure $task) use (&$tasks): void {
                $tasks[] = $task;
            },
            $this->root . '/prod/'
        );
    }
}
