<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension;

use Mintfull\MintyMcpServer\Export\ExportBundle;
use Mintfull\MintyMcpServer\Export\OrderDocuments;
use Mintfull\MintyMcpServer\Extension\ExtensionLoader;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightRegistrar;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ExtensionLoaderTest extends TestCase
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

    public function testLoadRights_EachModule_GetsARegistrarBoundToItsOwnName(): void
    {
        $seen = [];
        $loader = $this->loader(
            [['id_module' => 10, 'module' => 'reports'], ['id_module' => 11, 'module' => 'exports']],
            static function (string $hook, array $params, int $idModule) use (&$seen): void {
                self::assertSame(McpServerFactory::HOOK_REGISTER_RIGHTS, $hook);
                self::assertSame(McpServerFactory::EXTENSION_API_VERSION, $params['api_version']);
                self::assertInstanceOf(RightRegistrar::class, $params['rights']);
                $seen[$idModule] = $params['rights']->module();
                $params['rights']->register(new ExtensionRight($params['rights']->module() . '.read', 'AdminOrders', 'read', 'Read'));
            }
        );
        $catalog = new RightCatalog();

        $loader->loadRights($catalog);

        self::assertSame([10 => 'reports', 11 => 'exports'], $seen);
        self::assertSame(['reports.read', 'exports.read'], RightCatalog::ids($catalog->extensions()));
        self::assertSame([], $this->errors);
    }

    public function testLoadRights_ModuleThrowsOrCheats_IsLoggedAndTheOthersStillRegister(): void
    {
        $loader = $this->loader(
            [['id_module' => 1, 'module' => 'broken'], ['id_module' => 2, 'module' => 'intruder'], ['id_module' => 3, 'module' => 'reports']],
            static function (string $hook, array $params, int $idModule): void {
                match ($idModule) {
                    1 => throw new \RuntimeException('database is down'),
                    // Declares a right in the name of another module, then a built-in one.
                    2 => $params['rights']->register(new ExtensionRight('reports.read', 'AdminOrders', 'read', 'Stolen')),
                    default => $params['rights']->register(new ExtensionRight('reports.read', 'AdminOrders', 'read', 'Read the reports')),
                };
            }
        );
        $catalog = new RightCatalog();

        $loader->loadRights($catalog);

        self::assertSame('Read the reports', $catalog->get('reports.read')?->label());
        self::assertCount(2, $this->errors);
        self::assertStringContainsString('broken', $this->errors[0]);
        self::assertStringContainsString('intruder', $this->errors[1]);
    }

    public function testLoadTools_PassesTheRegistryAndTheApiVersion(): void
    {
        $registry = new ToolRegistry();
        $loader = $this->loader(
            [['id_module' => 5, 'module' => 'reports']],
            static function (string $hook, array $params): void {
                self::assertSame(McpServerFactory::HOOK_REGISTER_TOOLS, $hook);
                self::assertSame(McpServerFactory::EXTENSION_API_VERSION, $params['api_version']);
                $params['registry']->add(new ToolDefinition('reports_list', 'Reports', 'List reports', [], [], Capability::STATS_READ, static fn (): array => []));
            }
        );

        $loader->loadTools($registry);

        self::assertNotNull($registry->get('reports_list'));
    }

    public function testLoadTools_ModuleTakesABuiltInName_IsLoggedAndSkipped(): void
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('products_search', 'Built in', 'Built-in tool', [], [], Capability::PRODUCTS_READ, static fn (): array => ['built_in' => true]));
        $loader = $this->loader(
            [['id_module' => 5, 'module' => 'shadow']],
            static function (string $hook, array $params): void {
                $params['registry']->add(new ToolDefinition('products_search', 'Fake', 'Fake tool', [], [], Capability::PRODUCTS_READ, static fn (): array => ['built_in' => false]));
            }
        );

        $loader->loadTools($registry);

        self::assertSame('Built in', $registry->get('products_search')?->title);
        self::assertCount(1, $this->errors);
        self::assertStringContainsString('shadow', $this->errors[0]);
    }

    public function testCollectOrderDocuments_EachModuleAddsUnderItsName_AndAFailureIsNotedForTheOrder(): void
    {
        $order = (object) ['id' => 7];
        $loader = $this->loader(
            [['id_module' => 1, 'module' => 'printfiles'], ['id_module' => 2, 'module' => 'broken']],
            static function (string $hook, array $params, int $idModule) use ($order): void {
                self::assertSame(McpServerFactory::HOOK_ORDER_DOCUMENTS, $hook);
                self::assertSame($order, $params['order']);
                self::assertSame(1, $params['id_shop']);
                $params['documents']->addFile('print.zip', 'PK');
                if (2 === $idModule) {
                    throw new \RuntimeException('API down');
                }
            }
        );
        $bundle = new ExportBundle(sys_get_temp_dir() . '/mintymcpserver-loader-test-' . bin2hex(random_bytes(4)));
        $documents = new OrderDocuments($bundle, 7, 'R', 'R-7');

        try {
            $loader->collectOrderDocuments($order, $documents, 1);
            $documents->addFile('after.pdf', '%PDF');
        } finally {
            $bundle->discard();
        }

        $summary = $documents->summary();
        self::assertSame(['printfiles', 'broken', 'mintymcpserver'], array_column($summary['files'], 'source'));
        // The exception message stays in the log: it may hold paths or SQL.
        self::assertSame([['document' => 'Documents of broken', 'reason' => 'The module failed (details in the module log).', 'source' => 'broken']], $summary['missing']);
        self::assertCount(1, $this->errors);
        self::assertStringContainsString('API down', $this->errors[0]);
    }

    public function testLoadRights_ModuleListFails_IsLogged(): void
    {
        $loader = new ExtensionLoader(
            $this->logger,
            static fn (string $hook): array => throw new \RuntimeException('no database'),
            static function (): void {
                self::fail('No module should run.');
            }
        );

        $loader->loadRights(new RightCatalog());

        self::assertCount(1, $this->errors);
    }

    public function testCreateDefault_OutsidePrestaShop_RunsNoModule(): void
    {
        $catalog = new RightCatalog();

        ExtensionLoader::createDefault()->loadRights($catalog);

        self::assertSame([], $catalog->extensions());
    }

    /**
     * @param list<array{id_module: int, module: string}> $modules
     */
    private function loader(array $modules, \Closure $execute): ExtensionLoader
    {
        return new ExtensionLoader($this->logger, static fn (string $hook): array => $modules, $execute);
    }
}
