<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute;

use Mintfull\MintyMcpServer\Extension\Attribute\AttributeExtensions;
use Mintfull\MintyMcpServer\Extension\Attribute\CacheFile;
use Mintfull\MintyMcpServer\Extension\Attribute\ModuleScanner;
use Mintfull\MintyMcpServer\Extension\Attribute\OnceLog;
use Mintfull\MintyMcpServer\Extension\ExtensionLoader;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\BlockTools;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\PingTool;
use Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures\WeatherTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class AttributeExtensionsTest extends TestCase
{
    /** @var list<string> */
    private array $errors = [];

    private ModuleLogger&MockObject $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(ModuleLogger::class);
        $this->logger->method('error')->willReturnCallback(function (string $message): void {
            $this->errors[] = $message;
        });
    }

    public function testLoadRights_ModuleWithReadAndWriteTools_DeclaresBothDefaultRightsOnTheModulesPage(): void
    {
        $catalog = new RightCatalog();

        $this->extensions([$this->module('everblock', 'Ever Block', BlockTools::class)])->loadRights($catalog, []);

        $read = $catalog->get('everblock.tools.read');
        $write = $catalog->get('everblock.tools.write');
        self::assertInstanceOf(ExtensionRight::class, $read);
        self::assertInstanceOf(ExtensionRight::class, $write);
        self::assertSame('AdminModulesSf', $read->tabClassName());
        self::assertSame('read', $read->permission());
        self::assertSame('update', $write->permission());
        self::assertSame('Use the read-only MCP tools of Ever Block', $read->label());
        self::assertSame('Ever Block', $read->groupLabel());
        self::assertTrue($read->isSensitive());
        self::assertSame([], $this->errors);
    }

    public function testLoadRights_OnlyWriteTools_DeclaresOnlyTheWriteRight(): void
    {
        $catalog = new RightCatalog();

        $this->extensions([$this->module('monitor', 'Monitor <b>', PingTool::class)])->loadRights($catalog, []);

        self::assertSame(['monitor.tools.write'], RightCatalog::ids($catalog->extensions()));
        self::assertSame('Monitor', $catalog->extensions()[0]->groupLabel());
    }

    public function testLoadRights_RightAlreadyDeclaredByTheModuleHook_IsKept(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(new ExtensionRight('everblock.tools.read', 'AdminEverBlock', 'read', 'Read the blocks'), 'everblock');

        $this->extensions([$this->module('everblock', 'Ever Block', BlockTools::class)])->loadRights($catalog, []);

        self::assertSame('AdminEverBlock', $catalog->get('everblock.tools.read') instanceof ExtensionRight ? $catalog->get('everblock.tools.read')->tabClassName() : null);
        self::assertSame([], $this->errors);
    }

    public function testLoadTools_AttributeTools_AreRegisteredWithTheirRights(): void
    {
        $extensions = $this->extensions([
            $this->module('everblock', 'Ever Block', BlockTools::class),
            $this->module('weather', 'Weather', WeatherTools::class),
        ]);
        $catalog = new RightCatalog();
        $extensions->loadRights($catalog, []);
        $catalog->freeze();
        $registry = new ToolRegistry($catalog);

        $extensions->loadTools($registry, $catalog, []);

        self::assertSame('everblock.tools.read', $registry->get('everblock_blocks_list')?->capability?->id());
        self::assertSame('everblock.tools.write', $registry->get('everblock_block_delete')?->capability?->id());
        // meta "minty/right" names a built-in right instead of the default one.
        self::assertSame(Capability::STATS_READ, $registry->get('everblock_blocks_shop')?->capability);
        self::assertSame('weather.tools.write', $registry->get('weather_get')?->capability?->id());
        self::assertSame([], $this->errors);
    }

    public function testLoadTools_DefaultRight_AlsoRequiresPersonalData(): void
    {
        $extensions = $this->extensions([$this->module('everblock', 'Ever Block', BlockTools::class)]);
        $catalog = new RightCatalog();
        $extensions->loadRights($catalog, []);
        $catalog->freeze();
        $registry = new ToolRegistry($catalog);

        $extensions->loadTools($registry, $catalog, []);

        self::assertSame([Capability::PERSONAL_DATA_READ], $registry->get('everblock_blocks_list')?->alsoRequires);
        self::assertSame([Capability::PERSONAL_DATA_READ], $registry->get('everblock_block_delete')?->alsoRequires);
        // A tool that names its right says what it touches: nothing added.
        self::assertSame([], $registry->get('everblock_blocks_shop')?->alsoRequires);
    }

    public function testLoadTools_SameErrorOnTheNextRequests_IsLoggedOnce(): void
    {
        $path = sys_get_temp_dir() . '/minty-once-log-' . bin2hex(random_bytes(4)) . '.json';
        $file = new CacheFile($path);
        $load = function () use ($file): void {
            $extensions = new AttributeExtensions(
                $this->logger,
                fn (bool $contextShopOnly): array => [$this->module('intruder', 'Intruder', BlockTools::class)],
                log: new OnceLog($this->logger, $file)
            );
            $extensions->loadTools(new ToolRegistry(new RightCatalog()), new RightCatalog(), []);
        };

        try {
            $load();
            $load();
            $load();
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        self::assertCount(3, $this->errors);
    }

    public function testLoadRights_KindsCachedForTheModuleVersion_AreReadFromTheCache(): void
    {
        $path = sys_get_temp_dir() . '/minty-rights-' . bin2hex(random_bytes(4)) . '.json';
        $file = new CacheFile($path);
        $extensions = fn (): AttributeExtensions => new AttributeExtensions(
            $this->logger,
            fn (bool $contextShopOnly): array => [$this->module('everblock', 'Ever Block', BlockTools::class)],
            rightsCache: $file
        );

        try {
            $first = new RightCatalog();
            $extensions()->loadRights($first, []);
            $cached = $file->read();
            self::assertSame([['read', 'write']], array_values($cached));

            // Proof that the next request trusts the cache: a write-only entry declares the write right only.
            $file->write(array_map(static fn (): array => ['write'], $cached));
            $second = new RightCatalog();
            $extensions()->loadRights($second, []);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }

        self::assertSame(['everblock.tools.read', 'everblock.tools.write'], RightCatalog::ids($first->extensions()));
        self::assertSame(['everblock.tools.write'], RightCatalog::ids($second->extensions()));
    }

    public function testOnceLog_NewModuleVersion_LogsTheErrorAgain(): void
    {
        $log = new OnceLog($this->logger);

        $log->error('everblock@1.0.0', 'Broken.');
        $log->error('everblock@1.0.0', 'Broken.');
        $log->error('everblock@1.1.0', 'Broken.');

        self::assertSame(['Broken.', 'Broken.'], $this->errors);
    }

    public function testCacheFile_InvalidUtf8_IsWrittenAndReadBack(): void
    {
        $path = sys_get_temp_dir() . '/minty-cache-' . bin2hex(random_bytes(4)) . '.json';
        $file = new CacheFile($path);

        try {
            self::assertTrue($file->write(['ever@1.0.0' => ['label' => "Ever \xB1 Block"]]));
            self::assertSame(['ever@1.0.0' => ['label' => "Ever \u{FFFD} Block"]], $file->read());
        } finally {
            unlink($path);
        }
    }

    public function testCacheFile_MissingDirectory_IsCreated(): void
    {
        $directory = sys_get_temp_dir() . '/minty-cache-dir-' . bin2hex(random_bytes(4));
        $file = new CacheFile($directory . '/cache.json');

        try {
            self::assertTrue($file->write(['a' => 1]));
            self::assertSame(['a' => 1], $file->read());
        } finally {
            if (is_file($directory . '/cache.json')) {
                unlink($directory . '/cache.json');
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mainFiles(): iterable
    {
        yield 'declared' => ["<?php class Foo extends Module {\n    public function isMcpCompliant(): bool { return true; }\n}", true];
        yield 'line break before the name' => ["<?php class Foo extends Module { public function\n    isMcpCompliant(): bool { return true; } }", true];
        yield 'longer name' => ['<?php class Foo extends Module { public function isMcpCompliantSoon() {} }', false];
        yield 'other case' => ["<?php class Foo extends Module { public function ISMCPCOMPLIANT() {} }", true];
        yield 'not declared' => ['<?php class Foo extends Module {}', false];
        yield 'only called' => ['<?php $module->isMcpCompliant();', false];
    }

    #[DataProvider('mainFiles')]
    public function testDeclaresMcpCompliance_MainFile_TellsWhetherToBuildTheModule(string $code, bool $expected): void
    {
        $path = sys_get_temp_dir() . '/minty-main-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($path, $code);

        try {
            self::assertSame($expected, ModuleScanner::declaresMcpCompliance($path));
        } finally {
            unlink($path);
        }
    }

    public function testDeclaresMcpCompliance_MissingFile_IsFalse(): void
    {
        self::assertFalse(ModuleScanner::declaresMcpCompliance(sys_get_temp_dir() . '/minty-missing-' . bin2hex(random_bytes(4)) . '.php'));
    }

    public function testCacheFile_OutsidePrestaShop_StoresNothing(): void
    {
        self::assertFalse(CacheFile::inCacheDir('mintymcpserver/test.json')->write(['a' => 1]));
        self::assertSame([], CacheFile::inCacheDir('mintymcpserver/test.json')->read());
    }

    public function testLoadTools_ModuleHookedOnTheToolsHook_IsLeftToTheHook(): void
    {
        $extensions = $this->extensions([$this->module('everblock', 'Ever Block', BlockTools::class)]);
        $catalog = new RightCatalog();
        $extensions->loadRights($catalog, ['everblock']);
        $registry = new ToolRegistry($catalog);

        $extensions->loadTools($registry, $catalog, ['everblock']);

        self::assertSame([], $catalog->extensions());
        self::assertSame([], $registry->all());
    }

    public function testLoadTools_DefaultRightsNotDeclared_AreLoggedAndOnlyTheToolsWithTheirOwnRightKept(): void
    {
        $catalog = new RightCatalog();
        $registry = new ToolRegistry($catalog);

        // loadRights() never ran for this module: its default rights are unknown.
        $this->extensions([$this->module('intruder', 'Intruder', BlockTools::class)])->loadTools($registry, $catalog, []);

        self::assertNull($registry->get('intruder_blocks_list'));
        self::assertNotNull($registry->get('intruder_blocks_shop'));
        self::assertCount(3, $this->errors);
        self::assertStringContainsString('intruder.tools.read', $this->errors[0]);
    }

    public function testLoadTools_TakenName_IsLoggedAndTheOthersKept(): void
    {
        $catalog = new RightCatalog();
        $extensions = $this->extensions([$this->module('weather', 'Weather', WeatherTools::class)]);
        $extensions->loadRights($catalog, []);
        $registry = new ToolRegistry($catalog);
        $registry->reserveNamesOf(new class () implements \Mintfull\MintyMcpServer\Mcp\ToolProviderInterface {
            public function getTools(): array
            {
                return [new \Mintfull\MintyMcpServer\Mcp\ToolDefinition('weather_get', 'Built in', 'Built in', [], [], Capability::STATS_READ, static fn (): array => [])];
            }
        });

        $extensions->loadTools($registry, $catalog, []);

        self::assertNull($registry->get('weather_get'));
        self::assertCount(1, $this->errors);
        self::assertStringContainsString('already registered', $this->errors[0]);
    }

    public function testLoadTools_ModuleListFails_IsLogged(): void
    {
        $extensions = new AttributeExtensions($this->logger, static fn (bool $contextShopOnly): array => throw new \RuntimeException('no database'));

        $extensions->loadTools(new ToolRegistry(), new RightCatalog(), []);

        self::assertCount(1, $this->errors);
    }

    public function testExtensionLoader_SkipsTheModulesHookedOnTheToolsHook(): void
    {
        $hooks = [];
        $loader = new ExtensionLoader(
            $this->logger,
            static function (string $hook) use (&$hooks): array {
                $hooks[] = $hook;

                return McpServerFactory::HOOK_REGISTER_TOOLS === $hook ? [['id_module' => 4, 'module' => 'weather']] : [];
            },
            static function (): void {
            },
            $this->extensions([
                $this->module('everblock', 'Ever Block', BlockTools::class),
                $this->module('weather', 'Weather', WeatherTools::class),
            ])
        );
        $catalog = new RightCatalog();

        $loader->loadRights($catalog);
        $catalog->freeze();
        $registry = new ToolRegistry($catalog);
        $loader->loadTools($registry, $catalog);

        self::assertSame(['everblock.tools.read', 'everblock.tools.write'], RightCatalog::ids($catalog->extensions()));
        self::assertNotNull($registry->get('everblock_blocks_list'));
        self::assertNull($registry->get('weather_get'));
    }

    public function testClassesDeclaredIn_Source_ReturnsNamedClassesWithTheirNamespace(): void
    {
        $code = <<<'PHP'
            <?php
            namespace Vendor\Module\Mcp;

            use Foo\Bar;

            final class BlockTools
            {
                public function name(): string
                {
                    $anonymous = new class () {};

                    return self::class . BlockTools::class;
                }
            }

            enum Status: string {}
            abstract class BaseTools {}
            PHP;

        self::assertSame(['Vendor\Module\Mcp\BlockTools', 'Vendor\Module\Mcp\BaseTools'], ModuleScanner::classesDeclaredIn($code));
    }

    public function testToolClassesIn_ModuleDirectory_OnlyReadsSrcAsPsMcpServer(): void
    {
        $module = sys_get_temp_dir() . '/minty-module-' . bin2hex(random_bytes(4));
        $files = [
            'src/Mcp/ReportTools.php' => "<?php\nnamespace Vendor\\Report;\n#[PsMcpTool(name: 'a')]\nfinal class ReportTools {}\n",
            'src/Model/Report.php' => "<?php\nnamespace Vendor\\Report;\nfinal class Report {}\n",
            'src/vendor/lib/LibTools.php' => "<?php\n#[McpTool(name: 'b')]\nfinal class LibTools {}\n",
            'classes/LegacyTools.php' => "<?php\n#[PsMcpTool(name: 'c')]\nfinal class LegacyTools {}\n",
        ];
        foreach ($files as $file => $code) {
            if (!is_dir(dirname($module . '/' . $file))) {
                mkdir(dirname($module . '/' . $file), 0777, true);
            }
            file_put_contents($module . '/' . $file, $code);
        }

        try {
            self::assertSame([['class' => 'Vendor\Report\ReportTools', 'file' => 'src/Mcp/ReportTools.php']], ModuleScanner::toolClassesIn($module . '/'));
            self::assertSame([], ModuleScanner::toolClassesIn($module . '/classes'));
        } finally {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($module, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                /** @var \SplFileInfo $item */
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($module);
        }
    }

    public function testModules_OutsidePrestaShop_ListsNothing(): void
    {
        self::assertSame([], (new ModuleScanner($this->logger))->modules(true));
    }

    /**
     * @param list<array{module: string, version: string, label: string, dir: string, classes: list<array{class: string, file: string}>}> $modules
     */
    private function extensions(array $modules): AttributeExtensions
    {
        return new AttributeExtensions($this->logger, static fn (bool $contextShopOnly): array => $modules);
    }

    /**
     * @param class-string $class
     *
     * @return array{module: string, version: string, label: string, dir: string, classes: list<array{class: string, file: string}>}
     */
    private function module(string $name, string $label, string $class): array
    {
        return ['module' => $name, 'version' => '1.0.0', 'label' => $label, 'dir' => __DIR__ . '/Fixtures/', 'classes' => [['class' => $class, 'file' => 'unused.php']]];
    }
}
