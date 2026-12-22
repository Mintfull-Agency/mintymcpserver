<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\Compact\CompactToolList;
use Mintfull\MintyMcpServer\Mcp\McpServer;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolOutput;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\DenialReason;
use Mintfull\MintyMcpServer\Security\RateLimiter;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Compact mode, through the MCP server: what is listed, what the search returns, what the runners run.
 */
final class CompactToolListTest extends TestCase
{
    /** @var list<AuditEntry> */
    private array $audited = [];

    /** @var list<string> */
    private array $ran = [];

    public function testToolsList_CompactMode_ListsContextAndTheFourTools(): void
    {
        $response = $this->server()->handleMessage($this->request('tools/list'), $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]));

        self::assertSame(
            ['shop_get_context', CompactToolList::SEARCH_TOOL, CompactToolList::READ_TOOL, CompactToolList::WRITE_TOOL, CompactToolList::BATCH_TOOL],
            array_column($response['result']['tools'], 'name')
        );
        $annotations = array_column($response['result']['tools'], 'annotations', 'name');
        $write = $annotations[CompactToolList::WRITE_TOOL];
        self::assertTrue($write['destructiveHint']);
        self::assertFalse($write['readOnlyHint']);
        self::assertTrue($annotations[CompactToolList::READ_TOOL]['readOnlyHint']);
        // The write runners may run a tool that reaches outside the shop; no read-only tool does here.
        self::assertTrue($write['openWorldHint']);
        self::assertTrue($annotations[CompactToolList::BATCH_TOOL]['openWorldHint']);
        self::assertFalse($annotations[CompactToolList::READ_TOOL]['openWorldHint']);
        self::assertFalse($annotations[CompactToolList::SEARCH_TOOL]['openWorldHint']);
    }

    #[DataProvider('openWorldToolProvider')]
    public function testReadRunner_OpenWorldTool_IsOpenWorldOnlyWhenTheToolIsReadOnly(bool $readOnly, bool $expected): void
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('other_module_tool', 'Tool', 'Tool of another module.', [], [], Capability::PRODUCTS_UPDATE, static fn (): array => [], readOnly: $readOnly, openWorld: true));

        $runner = (new CompactToolList($registry))->definition(CompactToolList::READ_TOOL);

        self::assertNotNull($runner);
        self::assertSame($expected, $runner->openWorld);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function openWorldToolProvider(): iterable
    {
        yield 'read-only tool: the read runner can run it' => [true, true];
        yield 'write tool: the read runner refuses it' => [false, false];
    }

    public function testToolsList_FullMode_IsUnchanged(): void
    {
        $response = $this->server(compact: false)->handleMessage($this->request('tools/list'), $this->context([Capability::PRODUCTS_READ]));

        self::assertSame(['shop_get_context', 'products_search', 'product_preview'], array_column($response['result']['tools'], 'name'));
    }

    public function testInitialize_CompactMode_TellsHowToReachTheTools(): void
    {
        $compact = $this->server()->handleMessage($this->request('initialize'), $this->context([]));
        $full = $this->server(compact: false)->handleMessage($this->request('initialize'), $this->context([]));

        self::assertStringContainsString(CompactToolList::SEARCH_TOOL, $compact['result']['instructions']);
        self::assertStringNotContainsString(CompactToolList::SEARCH_TOOL, $full['result']['instructions']);
    }

    public function testSearch_ReturnsOnlyToolsVisibleForTheToken(): void
    {
        $response = $this->call(CompactToolList::SEARCH_TOOL, ['query' => 'product'], [Capability::PRODUCTS_READ]);

        $names = array_column($response['result']['structuredContent']['tools'], 'name');
        self::assertContains('products_search', $names);
        self::assertNotContains('product_update', $names);
        self::assertNotContains('product_delete', $names);
        self::assertNotContains('shop_get_context', $names);
        $first = $response['result']['structuredContent']['tools'][0];
        self::assertArrayHasKey('inputSchema', $first);
        self::assertArrayHasKey('annotations', $first);
        self::assertSame(CompactToolList::READ_TOOL, $first['run_with']);
    }

    public function testSearch_WriteToolVisible_SaysToRunItWithTheWriteRunner(): void
    {
        $response = $this->call(CompactToolList::SEARCH_TOOL, ['query' => 'modifier produit'], [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]);

        $tool = $response['result']['structuredContent']['tools'][0];
        self::assertSame('product_update', $tool['name']);
        self::assertSame(CompactToolList::WRITE_TOOL, $tool['run_with']);
        self::assertSame(CompactToolList::SEARCH_TOOL, $this->audited[0]->tool);
    }

    public function testRunRead_ReadTool_RunsItAndAuditsTheRealName(): void
    {
        $response = $this->call(CompactToolList::READ_TOOL, ['name' => 'products_search', 'arguments' => ['query' => 'mug']], [Capability::PRODUCTS_READ]);

        self::assertFalse($response['result']['isError']);
        self::assertSame(['found' => 'mug'], $response['result']['structuredContent']);
        self::assertSame(['products_search'], $this->ran);
        self::assertCount(1, $this->audited);
        self::assertSame('products_search', $this->audited[0]->tool);
        self::assertSame(AuditEntry::STATUS_OK, $this->audited[0]->status);
    }

    public function testRunRead_ToolWithImages_KeepsTheImages(): void
    {
        $response = $this->call(CompactToolList::READ_TOOL, ['name' => 'product_preview'], [Capability::PRODUCTS_READ]);

        self::assertSame('image', $response['result']['content'][2]['type']);
        self::assertSame(base64_encode('JPEGBYTES'), $response['result']['content'][2]['data']);
    }

    public function testRunRead_WriteTool_IsRefusedWithoutRunningIt(): void
    {
        $response = $this->call(CompactToolList::READ_TOOL, ['name' => 'product_update', 'arguments' => ['id' => 1]], [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]);

        self::assertTrue($response['result']['isError']);
        self::assertSame('wrong_runner', $response['result']['structuredContent']['error']['code']);
        self::assertStringContainsString(CompactToolList::WRITE_TOOL, $response['result']['content'][0]['text']);
        self::assertSame([], $this->ran);
        self::assertSame('product_update', $this->audited[0]->tool);
        self::assertSame(AuditEntry::STATUS_INVALID, $this->audited[0]->status);
    }

    public function testRunWrite_ReadTool_IsRefused(): void
    {
        $response = $this->call(CompactToolList::WRITE_TOOL, ['name' => 'products_search'], [Capability::PRODUCTS_READ]);

        self::assertSame('wrong_runner', $response['result']['structuredContent']['error']['code']);
        self::assertStringContainsString(CompactToolList::READ_TOOL, $response['result']['content'][0]['text']);
        self::assertSame([], $this->ran);
    }

    public function testRunWrite_WriteTool_RunsItAndAuditsTheRealName(): void
    {
        $response = $this->call(CompactToolList::WRITE_TOOL, ['name' => 'product_update', 'arguments' => ['id' => 4]], [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]);

        self::assertFalse($response['result']['isError']);
        self::assertSame(['updated' => 4], $response['result']['structuredContent']);
        self::assertSame('product_update', $this->audited[0]->tool);
    }

    public function testRunWrite_ToolNotVisibleForTheToken_AnswersLikeAnUnknownTool(): void
    {
        $hidden = $this->call(CompactToolList::WRITE_TOOL, ['name' => 'product_delete'], [Capability::PRODUCTS_READ]);
        $missing = $this->call(CompactToolList::WRITE_TOOL, ['name' => 'does_not_exist'], [Capability::PRODUCTS_READ]);

        self::assertSame('unknown_tool', $hidden['result']['structuredContent']['error']['code']);
        self::assertSame('unknown_tool', $missing['result']['structuredContent']['error']['code']);
        self::assertSame([], $this->ran);
        self::assertSame(CompactToolList::WRITE_TOOL, $this->audited[0]->tool);
    }

    public function testRunRead_ArgumentsOfTheTargetAreStillChecked(): void
    {
        $response = $this->call(CompactToolList::READ_TOOL, ['name' => 'products_search', 'arguments' => ['unexpected' => 1]], [Capability::PRODUCTS_READ]);

        self::assertSame('invalid_argument', $response['result']['structuredContent']['error']['code']);
        self::assertSame('products_search', $this->audited[0]->tool);
        self::assertSame([], $this->ran);
    }

    public function testRunRead_MalformedRunnerArguments_AreRefused(): void
    {
        $noName = $this->call(CompactToolList::READ_TOOL, ['arguments' => []], [Capability::PRODUCTS_READ]);
        $listArguments = $this->call(CompactToolList::READ_TOOL, ['name' => 'products_search', 'arguments' => [1, 2]], [Capability::PRODUCTS_READ]);
        $extra = $this->call(CompactToolList::READ_TOOL, ['name' => 'products_search', 'query' => 'mug'], [Capability::PRODUCTS_READ]);

        foreach ([$noName, $listArguments, $extra] as $response) {
            self::assertSame('invalid_argument', $response['result']['structuredContent']['error']['code']);
        }
        self::assertSame([], $this->ran);
    }

    public function testRunRead_RateLimited_IsRefusedOnce(): void
    {
        $response = $this->call(CompactToolList::READ_TOOL, ['name' => 'products_search'], [Capability::PRODUCTS_READ], rateLimited: true);

        self::assertSame('rate_limited', $response['result']['structuredContent']['error']['code']);
        self::assertCount(1, $this->audited);
        self::assertSame([], $this->ran);
    }

    public function testRunners_FullMode_StillAnswer(): void
    {
        $response = $this->call(CompactToolList::READ_TOOL, ['name' => 'products_search'], [Capability::PRODUCTS_READ], compact: false);

        self::assertFalse($response['result']['isError']);
        self::assertSame(['products_search'], $this->ran);
    }

    public function testPromptsGet_CompactMode_AddsTheRunnerInstructions(): void
    {
        $context = $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]);
        $compact = $this->server()->handleMessage($this->request('prompts/get', ['name' => 'price_review']), $context);
        $full = $this->server(compact: false)->handleMessage($this->request('prompts/get', ['name' => 'price_review']), $context);

        $text = $compact['result']['messages'][0]['content']['text'];
        self::assertStringStartsWith('Compact tool list', $text);
        self::assertStringContainsString(CompactToolList::READ_TOOL . ' (read only): products_search', $text);
        self::assertStringContainsString('product_update', $text);
        self::assertStringEndsWith('Call products_search, then product_update.', $text);
        self::assertSame('Call products_search, then product_update.', $full['result']['messages'][0]['content']['text']);
    }

    public function testPromptPreamble_PromptNamingNoTool_StillExplainsTheRunners(): void
    {
        $preamble = (new CompactToolList(new ToolRegistry()))->promptPreamble('Write a nice text.');

        self::assertStringContainsString(CompactToolList::READ_TOOL, $preamble);
        self::assertStringContainsString(CompactToolList::WRITE_TOOL, $preamble);
    }

    private function server(bool $compact = true, bool $rateLimited = false): McpServer
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('shop_get_context', 'Context', 'Always visible', [], [], null, static fn (): array => ['ok' => true]));
        $registry->add(new ToolDefinition(
            'products_search',
            'Search products',
            'Find products by name or reference.',
            ['query' => ['type' => 'string']],
            [],
            Capability::PRODUCTS_READ,
            function (Args $args): array {
                $this->ran[] = 'products_search';

                return ['found' => (string) $args->string('query', '')];
            }
        ));
        $registry->add(new ToolDefinition(
            'product_preview',
            'Preview a product',
            'Product photo preview.',
            [],
            [],
            Capability::PRODUCTS_READ,
            static fn (): ToolOutput => ToolOutput::data(['count' => 1])->withImage('Photo #7', 'JPEGBYTES')
        ));
        $registry->add(new ToolDefinition(
            'product_update',
            'Update a product',
            'Change the price or texts of one product.',
            ['id' => ['type' => 'integer']],
            [],
            Capability::PRODUCTS_UPDATE,
            function (Args $args): array {
                $this->ran[] = 'product_update';

                return ['updated' => $args->requireInt('id')];
            },
            readOnly: false
        ));
        $registry->add(new ToolDefinition(
            'product_delete',
            'Delete a product',
            'Delete one product.',
            [],
            [],
            Capability::PRODUCTS_DELETE,
            function (): array {
                $this->ran[] = 'product_delete';

                return [];
            },
            readOnly: false,
            destructive: true
        ));
        $registry->addPrompt(new PromptDefinition(
            'price_review',
            'Price review',
            'Review prices',
            [],
            [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE],
            static fn (): string => 'Call products_search, then product_update.'
        ));

        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->method('add')->willReturnCallback(function (AuditEntry $entry): void {
            $this->audited[] = $entry;
        });
        $rateLimiter = $this->createStub(RateLimiter::class);
        $rateLimiter->method('isExceeded')->willReturn($rateLimited);

        return new McpServer($registry, $auditLog, $rateLimiter, '1.0.0', 'Test shop', $this->createStub(ModuleLogger::class), $compact);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<Capability> $effective
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $arguments, array $effective, bool $compact = true, bool $rateLimited = false): array
    {
        $response = $this->server($compact, $rateLimited)->handleMessage(
            $this->request('tools/call', ['name' => $name, 'arguments' => $arguments]),
            $this->context($effective)
        );
        self::assertIsArray($response);

        return $response;
    }

    /**
     * @param list<Capability> $effective
     */
    private function context(array $effective): AuthContext
    {
        $denials = [];
        foreach (Capability::cases() as $capability) {
            if (!in_array($capability, $effective, true)) {
                $denials[$capability->value] = DenialReason::NOT_GRANTED_TO_TOKEN;
            }
        }

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($effective, $denials),
            '127.0.0.1'
        );
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];
    }
}
