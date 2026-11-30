<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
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
use PHPUnit\Framework\TestCase;

final class McpServerTest extends TestCase
{
    /** @var list<AuditEntry> */
    private array $audited = [];

    public function testInitialize_KnownVersion_IsEchoed(): void
    {
        $response = $this->server()->handleMessage($this->request('initialize', ['protocolVersion' => '2025-03-26']), $this->context([]));

        self::assertSame('2025-03-26', $response['result']['protocolVersion']);
        self::assertSame(['tools' => ['listChanged' => false], 'prompts' => ['listChanged' => false]], $response['result']['capabilities']);
    }

    public function testInitialize_UnknownVersion_FallsBack(): void
    {
        $response = $this->server()->handleMessage($this->request('initialize', ['protocolVersion' => '1999-01-01']), $this->context([]));

        self::assertSame(McpServer::FALLBACK_PROTOCOL_VERSION, $response['result']['protocolVersion']);
    }

    public function testNotification_ReturnsNoResponse(): void
    {
        self::assertNull($this->server()->handleMessage(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $this->context([])));
    }

    public function testUnknownMethod_ReturnsMethodNotFound(): void
    {
        $response = $this->server()->handleMessage($this->request('sampling/createMessage'), $this->context([]));

        self::assertSame(-32601, $response['error']['code']);
    }

    public function testToolsList_HidesToolsWithoutEffectiveCapability(): void
    {
        $response = $this->server()->handleMessage($this->request('tools/list'), $this->context([Capability::PRODUCTS_READ]));

        self::assertSame(['shop_get_context', 'read_tool', 'picture_tool'], array_column($response['result']['tools'], 'name'));
    }

    public function testToolsCall_MissingCapability_IsDeniedAndAudited(): void
    {
        $response = $this->server()->handleMessage(
            $this->request('tools/call', ['name' => 'write_tool', 'arguments' => []]),
            $this->context([Capability::PRODUCTS_READ])
        );

        self::assertTrue($response['result']['isError']);
        self::assertStringContainsString('products.delete', $response['result']['content'][0]['text']);
        self::assertSame('permission_denied', $response['result']['structuredContent']['error']['code']);
        self::assertStringContainsString('Create a new token', $response['result']['structuredContent']['error']['how_to_fix']);
        self::assertSame(AuditEntry::STATUS_DENIED, $this->audited[0]->status);
    }

    public function testToolsCall_Allowed_ReturnsTextAndStructuredContent(): void
    {
        $response = $this->server()->handleMessage(
            $this->request('tools/call', ['name' => 'read_tool', 'arguments' => ['id' => 7]]),
            $this->context([Capability::PRODUCTS_READ])
        );

        self::assertFalse($response['result']['isError']);
        self::assertSame(['id' => 7], $response['result']['structuredContent']);
        self::assertSame('{"id":7}', $response['result']['content'][0]['text']);
        self::assertSame(AuditEntry::STATUS_OK, $this->audited[0]->status);
    }

    public function testToolsCall_InvalidArguments_ReturnsToolError(): void
    {
        $response = $this->server()->handleMessage(
            $this->request('tools/call', ['name' => 'read_tool', 'arguments' => ['id' => 'abc']]),
            $this->context([Capability::PRODUCTS_READ])
        );

        self::assertTrue($response['result']['isError']);
        self::assertSame(AuditEntry::STATUS_INVALID, $this->audited[0]->status);
    }

    public function testToolsCall_UnexpectedException_HidesDetailsAndLogs(): void
    {
        $response = $this->server()->handleMessage(
            $this->request('tools/call', ['name' => 'shop_get_context', 'arguments' => ['crash' => true]]),
            $this->context([])
        );

        self::assertTrue($response['result']['isError']);
        self::assertStringNotContainsString('secret detail', $response['result']['content'][0]['text']);
        self::assertSame('internal_error', $response['result']['structuredContent']['error']['code']);
        self::assertStringContainsString('How to fix', $response['result']['content'][0]['text']);
    }

    public function testToolsCall_RateLimited_IsRefused(): void
    {
        $response = $this->server(true)->handleMessage(
            $this->request('tools/call', ['name' => 'shop_get_context', 'arguments' => []]),
            $this->context([])
        );

        self::assertTrue($response['result']['isError']);
        self::assertSame(AuditEntry::STATUS_RATE_LIMITED, $this->audited[0]->status);
    }

    public function testToolsCall_NonFiniteArgument_IsRejectedBeforeTheHandlerAndAudited(): void
    {
        $response = $this->server()->handleMessage(
            $this->request('tools/call', ['name' => 'read_tool', 'arguments' => ['id' => INF]]),
            $this->context([Capability::PRODUCTS_READ])
        );

        self::assertTrue($response['result']['isError']);
        self::assertCount(1, $this->audited);
        self::assertSame(AuditEntry::STATUS_INVALID, $this->audited[0]->status);
    }

    public function testToolsCall_UnknownArgument_IsRejectedAndAudited(): void
    {
        $response = $this->server()->handleMessage(
            $this->request('tools/call', ['name' => 'read_tool', 'arguments' => ['id' => 1, 'x' => 1.0]]),
            $this->context([Capability::PRODUCTS_READ])
        );

        self::assertTrue($response['result']['isError']);
        self::assertStringContainsString('Unknown argument', $response['result']['content'][0]['text']);
        self::assertCount(1, $this->audited);
    }

    public function testToolsCall_AuditWriteFails_ToolResultIsStillReturned(): void
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('shop_get_context', 'Public', 'Always visible', [], [], null, static fn (): array => ['ok' => true]));
        $auditLog = $this->createStub(AuditLogRepository::class);
        $auditLog->method('add')->willThrowException(new \RuntimeException('db down'));
        $rateLimiter = $this->createStub(RateLimiter::class);

        $response = (new McpServer($registry, $auditLog, $rateLimiter, '1.0.0', 'Test shop', $this->createStub(ModuleLogger::class)))->handleMessage(
            $this->request('tools/call', ['name' => 'shop_get_context', 'arguments' => []]),
            $this->context([])
        );

        self::assertFalse($response['result']['isError']);
    }

    public function testRegistry_ThirdPartyToolWithoutCapability_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ToolRegistry())->add(new ToolDefinition('custom_read', 'Custom', 'No capability', [], [], null, static fn (): array => []));
    }

    public function testToolsCall_UnknownTool_IsInvalidParams(): void
    {
        $response = $this->server()->handleMessage($this->request('tools/call', ['name' => 'nope']), $this->context([]));

        self::assertSame(-32602, $response['error']['code']);
    }

    public function testToolsCall_ToolOutputWithImage_AddsImageContent(): void
    {
        $response = $this->server()->handleMessage($this->request('tools/call', ['name' => 'picture_tool']), $this->context([Capability::PRODUCTS_READ]));

        $content = $response['result']['content'];
        self::assertCount(3, $content);
        self::assertSame(['type' => 'text', 'text' => 'Photo #7'], $content[1]);
        self::assertSame(['type' => 'image', 'data' => base64_encode('JPEGBYTES'), 'mimeType' => 'image/jpeg'], $content[2]);
        self::assertSame(['count' => 1], $response['result']['structuredContent']);
    }

    public function testPromptsList_HidesPromptsWithoutEveryCapability(): void
    {
        $readOnly = $this->server()->handleMessage($this->request('prompts/list'), $this->context([Capability::PRODUCTS_READ]));
        $writer = $this->server()->handleMessage($this->request('prompts/list'), $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]));

        self::assertSame([], $readOnly['result']['prompts']);
        self::assertSame('import_prompt', $writer['result']['prompts'][0]['name']);
        self::assertTrue($writer['result']['prompts'][0]['arguments'][0]['required']);
    }

    public function testPromptsGet_BuildsTheUserMessage(): void
    {
        $response = $this->server()->handleMessage(
            $this->request('prompts/get', ['name' => 'import_prompt', 'arguments' => ['file' => '  stock.csv ']]),
            $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE])
        );

        self::assertSame(
            [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Import stock.csv']]],
            $response['result']['messages']
        );
    }

    public function testPromptsGet_MissingArgumentOrRight_IsInvalidParams(): void
    {
        $missing = $this->server()->handleMessage(
            $this->request('prompts/get', ['name' => 'import_prompt']),
            $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE])
        );
        $denied = $this->server()->handleMessage(
            $this->request('prompts/get', ['name' => 'import_prompt', 'arguments' => ['file' => 'a.csv']]),
            $this->context([Capability::PRODUCTS_READ])
        );

        self::assertSame(-32602, $missing['error']['code']);
        self::assertSame(-32602, $denied['error']['code']);
        self::assertStringContainsString('Unknown prompt', $denied['error']['message']);
    }

    public function testPromptsGet_IsAuditedAndRateLimited(): void
    {
        $context = $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]);
        $this->server()->handleMessage($this->request('prompts/get', ['name' => 'import_prompt', 'arguments' => ['file' => 'a.csv']]), $context);
        $limited = $this->server(true)->handleMessage($this->request('prompts/get', ['name' => 'import_prompt', 'arguments' => ['file' => 'a.csv']]), $context);

        self::assertSame(['prompt:import_prompt', 'prompt:import_prompt'], array_map(static fn (AuditEntry $entry): string => $entry->tool, $this->audited));
        self::assertSame(AuditEntry::STATUS_RATE_LIMITED, $this->audited[1]->status);
        self::assertArrayHasKey('error', $limited);
    }

    public function testRegistry_PromptWithoutCapability_IsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ToolRegistry())->addPrompt(new PromptDefinition('free_prompt', 'Free', 'No right', [], [], static fn (): string => ''));
    }

    private function server(bool $rateLimited = false): McpServer
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('shop_get_context', 'Public', 'Always visible', ['crash' => ['type' => 'boolean']], [], null, static function (Args $args): array {
            if ($args->bool('crash', false)) {
                throw new \RuntimeException('secret detail');
            }

            return ['ok' => true];
        }));
        $registry->add(new ToolDefinition(
            'read_tool',
            'Read',
            'Needs products.read',
            ['id' => ['type' => 'integer']],
            [],
            Capability::PRODUCTS_READ,
            static fn (Args $args): array => ['id' => $args->requireInt('id')]
        ));
        $registry->add(new ToolDefinition(
            'write_tool',
            'Write',
            'Needs products.delete',
            [],
            [],
            Capability::PRODUCTS_DELETE,
            static fn (): array => ['deleted' => true],
            readOnly: false,
            destructive: true
        ));
        $registry->add(new ToolDefinition(
            'picture_tool',
            'Picture',
            'Returns a preview',
            [],
            [],
            Capability::PRODUCTS_READ,
            static fn (): ToolOutput => ToolOutput::data(['count' => 1])->withImage('Photo #7', 'JPEGBYTES')
        ));
        $registry->addPrompt(new PromptDefinition(
            'import_prompt',
            'Import',
            'Import a file',
            [['name' => 'file', 'description' => 'File name', 'required' => true]],
            [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE],
            static fn (array $arguments): string => 'Import ' . $arguments['file']
        ));

        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->method('add')->willReturnCallback(function (AuditEntry $entry): void {
            $this->audited[] = $entry;
        });
        $rateLimiter = $this->createStub(RateLimiter::class);
        $rateLimiter->method('isExceeded')->willReturn($rateLimited);

        return new McpServer($registry, $auditLog, $rateLimiter, '1.0.0', 'Test shop', $this->createStub(ModuleLogger::class));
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
