<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ModuleGuard;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolOutput;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\ModuleGuard\GuardedToolProvider;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleGuard;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleRequirement;
use Mintfull\MintyMcpServer\ModuleGuard\TableColumnsRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GuardedToolProviderTest extends TestCase
{
    private const STRUCTURE = ['demo_item' => ['id_demo_item', 'label']];

    private int $writes = 0;

    public function testGetTools_Wrapped_KeepsTheContractOfEachTool(): void
    {
        $inner = $this->inner()->getTools();
        $guarded = $this->provider(self::module('1.2.0'), self::STRUCTURE)->getTools();

        self::assertCount(count($inner), $guarded);
        foreach ($inner as $index => $tool) {
            self::assertEquals($tool->toMcpArray(), $guarded[$index]->toMcpArray());
            self::assertSame($tool->capability, $guarded[$index]->capability);
            self::assertSame($tool->undoable, $guarded[$index]->undoable);
            self::assertSame($tool->logArguments, $guarded[$index]->logArguments);
        }
    }

    /**
     * @param array{id: int, name: string, version: string, active: bool}|null $module
     * @param array<string, list<string>> $columns
     */
    #[DataProvider('provideRefusedShops')]
    public function testWriteTool_ModuleNotReady_RefusedAndNothingWritten(?array $module, array $columns): void
    {
        try {
            $this->call($this->provider($module, $columns), 'demo_write');
            self::fail('The write should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('demo_write refused', $e->getMessage());
        }

        self::assertSame(0, $this->writes);
    }

    /**
     * @return array<string, array{?array{id: int, name: string, version: string, active: bool}, array<string, list<string>>}>
     */
    public static function provideRefusedShops(): array
    {
        return [
            'module absent' => [null, []],
            'module inactive' => [self::module('1.2.0', false), self::STRUCTURE],
            'column missing' => [self::module('1.2.0'), ['demo_item' => ['id_demo_item']]],
            'column missing, version above range' => [self::module('9.0.0'), ['demo_item' => ['id_demo_item']]],
        ];
    }

    public function testWriteTool_VersionAboveRangeWithStructure_WritesAndWarns(): void
    {
        $result = $this->call($this->provider(self::module('9.0.0'), self::STRUCTURE), 'demo_write');

        self::assertSame(1, $this->writes);
        self::assertTrue($result['written']);
        self::assertCount(1, $result['warnings']);
        self::assertStringContainsString('demomodule 9.0.0 is installed', $result['warnings'][0]);
    }

    public function testWriteTool_VersionInRange_WritesWithoutWarning(): void
    {
        $result = $this->call($this->provider(self::module('1.2.0'), self::STRUCTURE), 'demo_write');

        self::assertSame(1, $this->writes);
        self::assertArrayNotHasKey('warnings', $result);
    }

    public function testReadTool_ModuleAbsent_LeftToTheTool(): void
    {
        $result = $this->call($this->provider(null, []), 'demo_read');

        self::assertSame(['read' => true, 'warnings' => ['own warning']], $result);
    }

    public function testReadTool_VersionAboveRange_KeepsTheToolWarningsAndAddsOne(): void
    {
        $result = $this->call($this->provider(self::module('9.0.0'), self::STRUCTURE), 'demo_read');

        self::assertCount(2, $result['warnings']);
        self::assertSame('own warning', $result['warnings'][0]);
        self::assertStringContainsString('tested with demomodule 1.0.0 to 1.5.0', $result['warnings'][1]);
    }

    public function testReadTool_StructureMissing_Refused(): void
    {
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('ps_demo_item.label missing');

        $this->call($this->provider(self::module('1.2.0'), ['demo_item' => ['id_demo_item']]), 'demo_read');
    }

    public function testWithWarnings_ToolOutput_KeepsImagesAndAddsWarnings(): void
    {
        $output = (new ToolOutput(['id' => 3]))->withImage('cover', 'bytes');

        $result = GuardedToolProvider::withWarnings($output, ['careful']);

        self::assertInstanceOf(ToolOutput::class, $result);
        self::assertSame(['id' => 3, 'warnings' => ['careful']], $result->data);
        self::assertCount(1, $result->images);
    }

    public function testGetPrompts_InnerProvider_PromptsKept(): void
    {
        $prompts = $this->provider(null, [])->getPrompts();

        self::assertCount(1, $prompts);
        self::assertSame('demo_prompt', $prompts[0]->name);
    }

    /**
     * @param array{id: int, name: string, version: string, active: bool}|null $module
     * @param array<string, list<string>> $columns
     */
    private function provider(?array $module, array $columns): GuardedToolProvider
    {
        $modules = $this->createMock(ModuleRepository::class);
        $modules->method('find')->willReturn($module);
        $repository = $this->createMock(TableColumnsRepository::class);
        $repository->method('columns')->willReturn($columns);
        $guard = new ModuleGuard($modules, $repository, $this->createStub(ModuleLogger::class));

        return new GuardedToolProvider(
            $this->inner(),
            new ModuleRequirement('demomodule', 'Demo module', '1.0.0', '1.5.0', self::STRUCTURE, 'demo_*'),
            $guard
        );
    }

    private function inner(): ToolProviderInterface
    {
        return new class (function (): void {
            ++$this->writes;
        }) implements ToolProviderInterface, PromptProviderInterface {
            public function __construct(private readonly \Closure $onWrite)
            {
            }

            public function getTools(): array
            {
                return [
                    new ToolDefinition(
                        'demo_read',
                        'Demo: read',
                        'Reads the demo items.',
                        [],
                        [],
                        Capability::CONTENT_READ,
                        static fn (Args $args, AuthContext $ctx): array => ['read' => true, 'warnings' => ['own warning']]
                    ),
                    new ToolDefinition(
                        'demo_write',
                        'Demo: write',
                        'Writes a demo item.',
                        [],
                        [],
                        Capability::CONTENT_UPDATE,
                        function (Args $args, AuthContext $ctx): array {
                            ($this->onWrite)();

                            return ['written' => true];
                        },
                        readOnly: false,
                        logArguments: false,
                        undoable: false
                    ),
                ];
            }

            public function getPrompts(): array
            {
                return [new PromptDefinition('demo_prompt', 'Demo', 'Demo prompt.', [], [Capability::CONTENT_READ], static fn (): string => 'Hello')];
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function call(ToolProviderInterface $provider, string $name): array
    {
        foreach ($provider->getTools() as $tool) {
            if ($name === $tool->name) {
                $result = ($tool->handler)(new Args([]), $this->context());
                self::assertIsArray($result);

                return $result;
            }
        }

        self::fail($name . ' not registered');
    }

    private function context(): AuthContext
    {
        $effective = Capability::cases();

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }

    /**
     * @return array{id: int, name: string, version: string, active: bool}
     */
    private static function module(string $version, bool $active = true): array
    {
        return ['id' => 7, 'name' => 'demomodule', 'version' => $version, 'active' => $active];
    }
}
