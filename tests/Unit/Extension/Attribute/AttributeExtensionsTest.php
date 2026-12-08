<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute;

use Mintfull\MintyMcpServer\Extension\Attribute\AttributeExtensions;
use Mintfull\MintyMcpServer\Extension\Attribute\ModuleScanner;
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

    public function testModules_OutsidePrestaShop_ListsNothing(): void
    {
        self::assertSame([], (new ModuleScanner($this->logger))->modules(true));
    }

    /**
     * @param list<array{module: string, label: string, dir: string, classes: list<array{class: string, file: string}>}> $modules
     */
    private function extensions(array $modules): AttributeExtensions
    {
        return new AttributeExtensions($this->logger, static fn (bool $contextShopOnly): array => $modules);
    }

    /**
     * @param class-string $class
     *
     * @return array{module: string, label: string, dir: string, classes: list<array{class: string, file: string}>}
     */
    private function module(string $name, string $label, string $class): array
    {
        return ['module' => $name, 'label' => $label, 'dir' => __DIR__ . '/Fixtures/', 'classes' => [['class' => $class, 'file' => 'unused.php']]];
    }
}
