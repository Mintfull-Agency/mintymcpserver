<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\Compact\CompactToolList;
use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmation;
use Mintfull\MintyMcpServer\Mcp\McpServer;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RateLimiter;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;
use PHPUnit\Framework\TestCase;

/**
 * The confirmation of the risky writes, through the MCP server: one check for every tool that declares dry_run.
 */
final class McpServerConfirmationTest extends TestCase
{
    /** @var list<AuditEntry> */
    private array $audited = [];

    /** @var list<array<string, mixed>> what the handlers received */
    private array $calls = [];

    private InMemoryWriteConfirmationRepository $repository;

    private const OVER_LIMIT_ID = 60;

    protected function setUp(): void
    {
        $this->repository = new InMemoryWriteConfirmationRepository();
    }

    public function testDryRun_ReturnsATokenInStructuredContentAndText(): void
    {
        $result = $this->call($this->server(), 'thing_delete', ['id' => 3]);

        self::assertFalse($result['isError']);
        self::assertTrue($this->calls[0]['dry_run']);
        $token = $result['structuredContent']['confirmation_token'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $token);
        self::assertArrayHasKey('confirmation_expires_at', $result['structuredContent']);
        self::assertStringContainsString($token, $result['content'][0]['text']);
        self::assertStringContainsString('confirmation_token "' . $token . '"', $result['content'][1]['text']);
        self::assertStringContainsString('call thing_delete again', $result['content'][1]['text']);
    }

    public function testWrite_WithTheTokenOfTheSameArguments_RunsOnce(): void
    {
        $server = $this->server();
        $token = $this->call($server, 'thing_delete', ['id' => 3, 'dry_run' => true])['structuredContent']['confirmation_token'];

        $result = $this->call($server, 'thing_delete', ['dry_run' => false, 'id' => 3, 'confirmation_token' => $token]);

        self::assertFalse($result['isError']);
        self::assertSame(['deleted' => 3], $result['structuredContent']);
        self::assertSame(['dry_run' => false, 'id' => 3], $this->calls[1]);
        // The one-time token never reaches the audit log.
        self::assertStringNotContainsString($token, (string) $this->audited[1]->arguments);
    }

    public function testWrite_WithoutToken_IsRefusedBeforeTheHandler(): void
    {
        $result = $this->call($this->server(), 'thing_delete', ['id' => 3, 'dry_run' => false]);

        self::assertTrue($result['isError']);
        self::assertSame('confirmation_required', $result['structuredContent']['error']['code']);
        self::assertSame(['confirmation_token' => 'missing'], $result['structuredContent']['error']['fields']);
        self::assertStringContainsString('dry_run=true', $result['structuredContent']['error']['how_to_fix']);
        self::assertSame([], $this->calls);
        self::assertSame(AuditEntry::STATUS_DENIED, $this->audited[0]->status);
    }

    public function testWrite_TokenOfOtherArguments_IsRefused(): void
    {
        $server = $this->server();
        $token = $this->call($server, 'thing_delete', ['id' => 3])['structuredContent']['confirmation_token'];

        $result = $this->call($server, 'thing_delete', ['id' => 4, 'dry_run' => false, 'confirmation_token' => $token]);

        self::assertSame(['confirmation_token' => 'other_arguments'], $result['structuredContent']['error']['fields']);
        self::assertCount(1, $this->calls);
    }

    public function testWrite_Replayed_IsRefused(): void
    {
        $server = $this->server();
        $token = $this->call($server, 'thing_delete', ['id' => 3])['structuredContent']['confirmation_token'];
        $this->call($server, 'thing_delete', ['id' => 3, 'dry_run' => false, 'confirmation_token' => $token]);

        $result = $this->call($server, 'thing_delete', ['id' => 3, 'dry_run' => false, 'confirmation_token' => $token]);

        self::assertSame(['confirmation_token' => 'used'], $result['structuredContent']['error']['fields']);
        self::assertCount(2, $this->calls);
        // The earlier write may have changed the shop: the refusal must not claim otherwise.
        $error = $result['structuredContent']['error'];
        self::assertStringNotContainsString('Nothing was changed', $error['message']);
        self::assertStringContainsString('consumed as soon as a write is attempted', $error['message']);
        self::assertStringContainsString('new simulation', $error['how_to_fix']);
    }

    public function testWrite_TokenThatCannotBeConsumed_IsAnInternalErrorWithAReference(): void
    {
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('The confirmation token could not be consumed.'));
        $server = $this->server(logger: $logger);
        $token = $this->call($server, 'thing_delete', ['id' => 3])['structuredContent']['confirmation_token'];
        $this->repository->failMarkUsed = true;

        $result = $this->call($server, 'thing_delete', ['id' => 3, 'dry_run' => false, 'confirmation_token' => $token]);

        self::assertTrue($result['isError']);
        self::assertSame('internal_error', $result['structuredContent']['error']['code']);
        self::assertMatchesRegularExpression('/\(reference [0-9a-f]{8}\)/', $result['structuredContent']['error']['message']);
        self::assertCount(1, $this->calls);
        self::assertSame(AuditEntry::STATUS_ERROR, $this->audited[1]->status);
    }

    public function testWrite_ToolDefaultingToWrite_NeedsTheTokenWhenDryRunIsLeftOut(): void
    {
        $result = $this->call($this->server(), 'thing_update', ['id' => 3]);

        self::assertSame(['confirmation_token' => 'missing'], $result['structuredContent']['error']['fields']);
        self::assertSame([], $this->calls);
    }

    public function testSettingOff_WritesWithoutTokenAndStillIssuesOne(): void
    {
        $server = $this->server(required: false);
        $dryRun = $this->call($server, 'thing_delete', ['id' => 3]);

        $result = $this->call($server, 'thing_delete', ['id' => 3, 'dry_run' => false]);

        self::assertArrayHasKey('confirmation_token', $dryRun['structuredContent']);
        self::assertStringContainsString('not required on this shop', $dryRun['content'][1]['text']);
        self::assertFalse($result['isError']);
        self::assertSame(['deleted' => 3], $result['structuredContent']);
    }

    public function testCompactRunner_GoesThroughTheSameCheck(): void
    {
        $server = $this->server();
        $dryRun = $this->call($server, CompactToolList::WRITE_TOOL, ['name' => 'thing_delete', 'arguments' => ['id' => 3]]);
        self::assertStringContainsString('call shop_run_write_tool again with name thing_delete', $dryRun['content'][1]['text']);

        $refused = $this->call($server, CompactToolList::WRITE_TOOL, ['name' => 'thing_delete', 'arguments' => ['id' => 3, 'dry_run' => false]]);
        $done = $this->call($server, CompactToolList::WRITE_TOOL, ['name' => 'thing_delete', 'arguments' => [
            'id' => 3,
            'dry_run' => false,
            'confirmation_token' => $dryRun['structuredContent']['confirmation_token'],
        ]]);

        self::assertSame('confirmation_required', $refused['structuredContent']['error']['code']);
        self::assertFalse($done['isError']);
        self::assertSame(['deleted' => 3], $done['structuredContent']);
    }

    public function testDryRunThatFails_IssuesNoToken(): void
    {
        $result = $this->call($this->server(), 'thing_delete', ['id' => 0]);

        self::assertTrue($result['isError']);
        self::assertSame([], $this->repository->rows);
    }

    public function testDryRunOfARefusedWrite_AsksForADryRunWithTheOverrideInsteadOfAToken(): void
    {
        $server = $this->server();

        $refused = $this->call($server, 'thing_price', ['id' => self::OVER_LIMIT_ID]);
        $confirmed = $this->call($server, 'thing_price', ['id' => self::OVER_LIMIT_ID, 'confirm_over_limit' => true]);
        $done = $this->call($server, 'thing_price', [
            'id' => self::OVER_LIMIT_ID,
            'confirm_over_limit' => true,
            'dry_run' => false,
            'confirmation_token' => $confirmed['structuredContent']['confirmation_token'],
        ]);

        self::assertFalse($refused['isError']);
        self::assertSame(['would_price' => self::OVER_LIMIT_ID, 'would_be_refused' => true], $refused['structuredContent']);
        self::assertStringContainsString('no confirmation_token was issued', $refused['content'][1]['text']);
        self::assertStringContainsString('with dry_run=true and the arguments that lift the refusal', $refused['content'][1]['text']);
        self::assertStringContainsString('confirm_over_limit true', $refused['content'][1]['text']);
        self::assertCount(1, $this->repository->rows);
        self::assertSame(['priced' => self::OVER_LIMIT_ID], $done['structuredContent']);
    }

    public function testDryRunOfARefusedWrite_SettingOff_AllowsTheWriteWithoutAnotherDryRun(): void
    {
        $result = $this->call($this->server(false), 'thing_price', ['id' => self::OVER_LIMIT_ID]);

        self::assertArrayNotHasKey('confirmation_token', $result['structuredContent']);
        self::assertStringContainsString('or directly with dry_run=false', $result['content'][1]['text']);
    }

    public function testTokenThatCannotBeStored_LeavesTheDryRunAnswer(): void
    {
        $this->repository->failInsert = true;

        $result = $this->call($this->server(), 'thing_delete', ['id' => 3]);

        self::assertFalse($result['isError']);
        self::assertArrayNotHasKey('confirmation_token', $result['structuredContent']);
        self::assertStringContainsString('No confirmation_token could be issued', $result['content'][1]['text']);
    }

    public function testInvalidTokenType_IsAnInvalidArgument(): void
    {
        $result = $this->call($this->server(), 'thing_delete', ['id' => 3, 'dry_run' => false, 'confirmation_token' => 12]);

        self::assertSame('invalid_argument', $result['structuredContent']['error']['code']);
        self::assertSame([], $this->calls);
    }

    public function testToolWithoutDefault_SettingOff_KeepsItsOwnDefault(): void
    {
        $result = $this->call($this->server(required: false), 'thing_purge', ['id' => 3]);

        // As in 2.0.0: the arguments reach the handler as given, and its own default (write) applies.
        self::assertSame(['purged' => 3], $result['structuredContent']);
        self::assertSame(['id' => 3], $this->calls[0]);
        self::assertSame([], $this->repository->rows);
    }

    public function testToolWithoutDefault_SettingOn_NeedsAnExplicitDryRun(): void
    {
        $server = $this->server();

        $refused = $this->call($server, 'thing_purge', ['id' => 3]);
        $dryRun = $this->call($server, 'thing_purge', ['id' => 3, 'dry_run' => true]);
        $done = $this->call($server, 'thing_purge', ['id' => 3, 'dry_run' => false, 'confirmation_token' => $dryRun['structuredContent']['confirmation_token']]);

        self::assertSame('invalid_argument', $refused['structuredContent']['error']['code']);
        self::assertStringContainsString('pass dry_run explicitly', $refused['structuredContent']['error']['message']);
        self::assertSame(['would_purge' => 3], array_diff_key($dryRun['structuredContent'], ['confirmation_token' => true, 'confirmation_expires_at' => true]));
        self::assertSame(['purged' => 3], $done['structuredContent']);
        self::assertCount(2, $this->calls);
    }

    public function testToolWithoutDefault_CalledWithoutDryRun_WarnsOncePerRequest(): void
    {
        foreach ([true, false] as $required) {
            $logger = $this->createMock(ModuleLogger::class);
            $logger->expects(self::once())->method('warning')
                ->with(self::stringContains('"thing_purge"'), self::arrayHasKey('tool'));
            $server = $this->server(required: $required, logger: $logger);

            $this->call($server, 'thing_purge', ['id' => 3]);
            $this->call($server, 'thing_purge', ['id' => 4]);
            // Called with dry_run: nothing to report.
            $this->call($server, 'thing_purge', ['id' => 3, 'dry_run' => true]);
        }
    }

    public function testToolWithDefault_CalledWithoutDryRun_DoesNotWarn(): void
    {
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::never())->method('warning');

        $this->call($this->server(logger: $logger), 'thing_delete', ['id' => 3]);
    }

    public function testConfirmationTokenOnAToolWithoutDryRun_IsRefusedAndNotAudited(): void
    {
        $result = $this->call($this->server(), 'thing_read', ['id' => 3, 'confirmation_token' => 'secret-token-value']);

        self::assertSame('invalid_argument', $result['structuredContent']['error']['code']);
        self::assertStringNotContainsString('secret-token-value', (string) $this->audited[0]->arguments);
    }

    public function testToolsList_AdvertisesTheConfirmationArgument(): void
    {
        $response = $this->server()->handleMessage(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->context());

        $tools = array_column($response['result']['tools'], null, 'name');
        self::assertArrayHasKey(WriteConfirmation::ARGUMENT, $tools['thing_delete']['inputSchema']['properties']);
        self::assertArrayNotHasKey(WriteConfirmation::ARGUMENT, $tools['thing_read']['inputSchema']['properties']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(McpServer $server, string $name, array $arguments): array
    {
        $response = $server->handleMessage(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]],
            $this->context()
        );
        self::assertIsArray($response);

        return $response['result'];
    }

    private function server(bool $required = true, ?ModuleLogger $logger = null): McpServer
    {
        $registry = new ToolRegistry();
        $handler = function (Args $args): array {
            $this->calls[] = $args->all();
            $id = (int) $args->requireInt('id');
            if ($id < 1) {
                throw new \Mintfull\MintyMcpServer\Exception\InvalidArgumentsException('No such thing.');
            }

            return $args->bool('dry_run', true) ? ['would_delete' => $id, 'note' => DryRun::IRREVERSIBLE] : ['deleted' => $id];
        };
        $registry->add(new ToolDefinition(
            'thing_delete',
            'Delete',
            'Deletes a thing.',
            ['id' => ['type' => 'integer'], 'dry_run' => ['type' => 'boolean', 'description' => DryRun::SCHEMA_DEFAULT_TRUE, 'default' => true]],
            ['id'],
            Capability::PRODUCTS_DELETE,
            $handler,
            readOnly: false,
            destructive: true
        ));
        $registry->add(new ToolDefinition(
            'thing_update',
            'Update',
            'Updates a thing.',
            ['id' => ['type' => 'integer'], 'dry_run' => ['type' => 'boolean', 'description' => DryRun::SCHEMA_DEFAULT_FALSE, 'default' => false]],
            ['id'],
            Capability::PRODUCTS_UPDATE,
            $handler,
            readOnly: false
        ));
        // As the price tools: above a limit, the preview says that the write would be refused.
        $registry->add(new ToolDefinition(
            'thing_price',
            'Price',
            'Prices a thing.',
            [
                'id' => ['type' => 'integer'],
                'confirm_over_limit' => ['type' => 'boolean'],
                'dry_run' => ['type' => 'boolean', 'default' => true],
            ],
            ['id'],
            Capability::PRODUCTS_UPDATE,
            function (Args $args): array {
                $this->calls[] = $args->all();
                $id = $args->requireInt('id');
                $over = self::OVER_LIMIT_ID === $id && true !== $args->bool('confirm_over_limit', false);

                return $args->bool('dry_run', true) ? ['would_price' => $id] + ($over ? ['would_be_refused' => true] : []) : ['priced' => $id];
            },
            readOnly: false
        ));
        $registry->add(new ToolDefinition('thing_read', 'Read', 'Reads a thing.', ['id' => ['type' => 'integer']], [], Capability::PRODUCTS_READ, static fn (): array => []));
        // An extension tool written before 2.1.0: no default declared, its handler simulates unless told otherwise... or not.
        $registry->add(new ToolDefinition(
            'thing_purge',
            'Purge',
            'Purges things.',
            ['id' => ['type' => 'integer'], 'dry_run' => ['type' => 'boolean', 'description' => 'true to simulate (default false).']],
            ['id'],
            Capability::PRODUCTS_DELETE,
            function (Args $args): array {
                $this->calls[] = $args->all();

                return $args->bool('dry_run', false) ? ['would_purge' => $args->requireInt('id')] : ['purged' => $args->requireInt('id')];
            },
            readOnly: false,
            destructive: true
        ));

        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->method('add')->willReturnCallback(function (AuditEntry $entry): int {
            $this->audited[] = $entry;

            return count($this->audited);
        });
        $rateLimiter = $this->createStub(RateLimiter::class);
        $rateLimiter->method('isExceeded')->willReturn(false);

        return new McpServer(
            $registry,
            $auditLog,
            $rateLimiter,
            '1.0.0',
            'Test shop',
            $logger ?? $this->createStub(ModuleLogger::class),
            false,
            null,
            new WriteConfirmation($this->repository),
            $required
        );
    }

    private function context(): AuthContext
    {
        $rights = [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE, Capability::PRODUCTS_DELETE];

        return new AuthContext(
            new Token(9, 5, 1, 'test', 'mcp_test', $rights, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(5),
            1,
            1,
            new AccessReport($rights, []),
            '127.0.0.1'
        );
    }
}
