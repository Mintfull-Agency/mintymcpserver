<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\Compact\CompactToolList;
use Mintfull\MintyMcpServer\Mcp\Compact\WriteBatch;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * shop_run_write_batch with the confirmation of risky writes: one token for the whole batch, which
 * covers only what was previewed.
 */
final class McpServerBatchConfirmationTest extends TestCase
{
    /** Id whose handler fails, in a dry run too. */
    private const FAILING_ID = 13;

    /** @var list<AuditEntry> */
    private array $audited = [];

    /** @var list<array<string, mixed>> what the handlers received */
    private array $calls = [];

    private float $now = 0.0;

    /** Seconds each handler takes. */
    private float $itemDuration = 0.0;

    private InMemoryWriteConfirmationRepository $repository;

    private const OVER_LIMIT_ID = 60;

    protected function setUp(): void
    {
        $this->repository = new InMemoryWriteConfirmationRepository();
    }

    public function testDryRun_IssuesOneTokenForTheBatchAndNoneForItsItems(): void
    {
        $answer = $this->batch($this->server(), [1, 2])['structuredContent'];

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $answer['confirmation_token']);
        self::assertSame([1, 2], $answer['confirmation_covers']);
        self::assertStringContainsString($answer['confirmation_token'], $answer['next_step']);
        self::assertSame(['would_delete' => 1], $answer['items'][0]['result']);
        self::assertCount(1, $this->repository->rows);
        self::assertSame(CompactToolList::BATCH_TOOL, array_values($this->repository->rows)[0]['tool']);
    }

    public function testRealRun_WithTheToken_RunsEveryItemOnce(): void
    {
        $server = $this->server();
        $token = $this->batch($server, [1, 2])['structuredContent']['confirmation_token'];
        $this->calls = [];

        $done = $this->batch($server, [1, 2], false, $token);
        $again = $this->batch($server, [1, 2], false, $token);

        self::assertSame(2, $done['structuredContent']['summary']['ok']);
        self::assertArrayNotHasKey('confirmation_token', $done['structuredContent']);
        self::assertSame([['dry_run' => false, 'id' => 1], ['dry_run' => false, 'id' => 2]], $this->calls);
        $error = $again['structuredContent']['error'];
        self::assertSame(['confirmation_token' => 'used'], $error['fields']);
        self::assertStringContainsString('changes_list', $error['how_to_fix']);
        foreach ($this->audited as $entry) {
            self::assertStringNotContainsString($token, $entry->arguments . $entry->message);
        }
    }

    /**
     * @param list<int> $ids
     */
    #[DataProvider('refusedRuns')]
    public function testRealRun_WithoutAValidToken_RunsNothing(array $ids, bool $withToken, string $reason): void
    {
        $server = $this->server();
        $token = $this->batch($server, [1, 2])['structuredContent']['confirmation_token'];
        $this->calls = [];
        $this->audited = [];

        $result = $this->batch($server, $ids, false, $withToken ? $token : null);

        self::assertTrue($result['isError']);
        self::assertSame('confirmation_required', $result['structuredContent']['error']['code']);
        self::assertSame(['confirmation_token' => $reason], $result['structuredContent']['error']['fields']);
        self::assertSame([], $this->calls);
        self::assertCount(1, $this->audited);
        self::assertSame(AuditEntry::STATUS_DENIED, $this->audited[0]->status);
        self::assertSame(CompactToolList::BATCH_TOOL, $this->audited[0]->tool);
    }

    /**
     * @return iterable<string, array{list<int>, bool, string}>
     */
    public static function refusedRuns(): iterable
    {
        yield 'no token' => [[1, 2], false, 'missing'];
        yield 'another item' => [[1, 3], true, 'other_arguments'];
        yield 'one item more' => [[1, 2, 3], true, 'other_arguments'];
        yield 'one item less' => [[1], true, 'other_arguments'];
        yield 'another order' => [[2, 1], true, 'other_arguments'];
    }

    public function testTokens_OfABatchAndOfADirectCall_AreNotInterchangeable(): void
    {
        $server = $this->server();
        $ofBatch = $this->batch($server, [1])['structuredContent']['confirmation_token'];
        $ofCall = $this->call($server, 'thing_delete', ['id' => 1])['structuredContent']['confirmation_token'];

        $batch = $this->batch($server, [1], false, $ofCall);
        $call = $this->call($server, 'thing_delete', ['id' => 1, 'dry_run' => false, 'confirmation_token' => $ofBatch]);

        self::assertSame(['confirmation_token' => 'other_tool'], $batch['structuredContent']['error']['fields']);
        self::assertSame(['confirmation_token' => 'other_tool'], $call['structuredContent']['error']['fields']);
    }

    public function testDryRun_WithAFailedItem_CoversOnlyTheOthers(): void
    {
        $server = $this->server();
        $answer = $this->batch($server, [1, self::FAILING_ID, 2])['structuredContent'];
        $token = $answer['confirmation_token'];

        $whole = $this->batch($server, [1, self::FAILING_ID, 2], false, $token);
        $covered = $this->batch($server, [1, 2], false, $token);

        self::assertSame([1, 3], $answer['confirmation_covers']);
        self::assertStringContainsString('only the items at positions 1, 3', $answer['next_step']);
        self::assertSame(['confirmation_token' => 'other_arguments'], $whole['structuredContent']['error']['fields']);
        self::assertSame(2, $covered['structuredContent']['summary']['ok']);
    }

    public function testDryRun_WithAnItemThatWouldBeRefused_CoversOnlyTheOthers(): void
    {
        $server = $this->server();
        $answer = $this->batch($server, [1, self::OVER_LIMIT_ID, 2], tool: 'thing_price')['structuredContent'];

        $covered = $this->batch($server, [1, 2], false, $answer['confirmation_token'], 'thing_price');

        self::assertSame(3, $answer['summary']['ok']);
        self::assertSame([1, 3], $answer['confirmation_covers']);
        self::assertStringContainsString('only the items at positions 1, 3', $answer['next_step']);
        self::assertStringContainsString('or would be refused: each needs its own dry run', $answer['next_step']);
        self::assertSame(2, $covered['structuredContent']['summary']['ok']);
    }

    public function testDryRun_WhereEveryItemWouldBeRefused_IssuesNoToken(): void
    {
        $answer = $this->batch($this->server(), [self::OVER_LIMIT_ID], tool: 'thing_price')['structuredContent'];

        self::assertArrayNotHasKey('confirmation_token', $answer);
        self::assertStringContainsString('each would be refused', $answer['next_step']);
        self::assertSame([], $this->repository->rows);
    }

    public function testDryRun_WhereEveryItemFails_IssuesNoToken(): void
    {
        $result = $this->batch($this->server(), [self::FAILING_ID]);

        self::assertTrue($result['isError']);
        self::assertArrayNotHasKey('confirmation_token', $result['structuredContent']);
        self::assertSame([], $this->repository->rows);
    }

    public function testDryRun_StoppedByTheTimeBudget_CoversOnlyThePreviewedItems(): void
    {
        $this->itemDuration = 4.0;

        $answer = $this->batch($this->server(), [1, 2, 3, 4])['structuredContent'];

        self::assertSame([3, 4], $answer['not_run']['positions']);
        self::assertSame([1, 2], $answer['confirmation_covers']);
    }

    public function testRealRun_StoppedByTheTimeBudget_HandsOverToATokenForTheRest(): void
    {
        $server = $this->server();
        $token = $this->batch($server, [1, 2, 3, 4])['structuredContent']['confirmation_token'];
        $this->itemDuration = 4.0;
        $this->calls = [];

        $first = $this->batch($server, [1, 2, 3, 4], false, $token)['structuredContent'];
        $replay = $this->batch($server, [1, 2], false, $first['confirmation_token']);
        $second = $this->batch($server, [3, 4], false, $first['confirmation_token'])['structuredContent'];

        self::assertSame([3, 4], $first['not_run']['positions']);
        self::assertSame([3, 4], $first['confirmation_covers']);
        self::assertStringContainsString($first['confirmation_token'], $first['next_step']);
        // The items already written are not covered by the new token.
        self::assertSame(['confirmation_token' => 'other_arguments'], $replay['structuredContent']['error']['fields']);
        self::assertSame(0, $second['summary']['not_run']);
        self::assertSame([1, 2, 3, 4], array_column($this->calls, 'id'));
    }

    public function testToolWithoutDryRun_InABatch_NeedsTheTokenToo(): void
    {
        $server = $this->server();
        $dryRun = $this->batch($server, [1], tool: 'thing_create')['structuredContent'];

        $refused = $this->batch($server, [1], false, tool: 'thing_create');
        $done = $this->batch($server, [1], false, $dryRun['confirmation_token'], 'thing_create');

        self::assertSame(WriteBatch::MODE_CHECK_ONLY, $dryRun['mode']);
        self::assertSame(['confirmation_token' => 'missing'], $refused['structuredContent']['error']['fields']);
        self::assertSame(1, $done['structuredContent']['summary']['ok']);
        self::assertSame([['id' => 1]], $this->calls);
    }

    public function testSettingOff_RunsWithoutTokenAndStillIssuesOne(): void
    {
        $server = $this->server(false);
        $dryRun = $this->batch($server, [1, 2])['structuredContent'];
        $this->itemDuration = 6.0;

        $run = $this->batch($server, [1, 2], false)['structuredContent'];

        self::assertArrayHasKey('confirmation_token', $dryRun);
        self::assertSame(1, $run['summary']['ok']);
        self::assertSame([2], $run['not_run']['positions']);
        self::assertArrayNotHasKey('confirmation_token', $run);
        self::assertStringContainsString('and the same dry_run', $run['next_step']);
    }

    public function testItemCarryingItsOwnToken_IsRefused(): void
    {
        $result = $this->call($this->server(), CompactToolList::BATCH_TOOL, [
            'name' => 'thing_delete',
            'items' => [['id' => 1], ['id' => 2, 'confirmation_token' => 'abc']],
        ]);

        self::assertSame('invalid_argument', $result['structuredContent']['error']['code']);
        self::assertStringContainsString('Item 2 sets confirmation_token', $result['structuredContent']['error']['message']);
        self::assertSame([], $this->calls);
    }

    public function testInvalidTokenType_IsAnInvalidArgument(): void
    {
        $result = $this->call($this->server(), CompactToolList::BATCH_TOOL, ['name' => 'thing_delete', 'items' => [['id' => 1]], 'dry_run' => false, 'confirmation_token' => 12]);

        self::assertSame('invalid_argument', $result['structuredContent']['error']['code']);
        self::assertSame([], $this->calls);
    }

    public function testTokenThatCannotBeConsumed_RunsNothing(): void
    {
        $server = $this->server();
        $token = $this->batch($server, [1])['structuredContent']['confirmation_token'];
        $this->repository->failMarkUsed = true;
        $this->calls = [];

        $result = $this->batch($server, [1], false, $token);

        self::assertSame('internal_error', $result['structuredContent']['error']['code']);
        self::assertSame([], $this->calls);
    }

    public function testTokenThatCannotBeStored_AsksForAnotherDryRun(): void
    {
        $this->repository->failInsert = true;

        $result = $this->batch($this->server(), [1]);

        self::assertFalse($result['isError']);
        self::assertArrayNotHasKey('confirmation_token', $result['structuredContent']);
        self::assertStringContainsString('run the dry run again', $result['structuredContent']['next_step']);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<string, mixed>
     */
    private function batch(McpServer $server, array $ids, bool $dryRun = true, ?string $token = null, string $tool = 'thing_delete'): array
    {
        return $this->call($server, CompactToolList::BATCH_TOOL, [
            'name' => $tool,
            'items' => array_map(static fn (int $id): array => ['id' => $id], $ids),
            'dry_run' => $dryRun,
        ] + (null === $token ? [] : ['confirmation_token' => $token]));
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

    private function server(bool $required = true): McpServer
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition(
            'thing_delete',
            'Delete',
            'Deletes a thing.',
            ['id' => ['type' => 'integer'], 'dry_run' => ['type' => 'boolean', 'default' => true]],
            ['id'],
            Capability::PRODUCTS_DELETE,
            function (Args $args): array {
                $this->calls[] = $args->all();
                $this->now += $this->itemDuration;
                $id = $args->requireInt('id');
                if (self::FAILING_ID === $id) {
                    throw new InvalidArgumentsException('No such thing.');
                }

                return $args->bool('dry_run', true) ? ['would_delete' => $id] : ['deleted' => $id];
            },
            readOnly: false,
            destructive: true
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
        $registry->add(new ToolDefinition(
            'thing_create',
            'Create',
            'Creates a thing.',
            ['id' => ['type' => 'integer']],
            ['id'],
            Capability::PRODUCTS_DELETE,
            function (Args $args): array {
                $this->calls[] = $args->all();

                return ['created' => $args->requireInt('id')];
            },
            readOnly: false
        ));

        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->method('add')->willReturnCallback(function (AuditEntry $entry): int {
            $this->audited[] = $entry;

            return count($this->audited);
        });

        return new McpServer(
            $registry,
            $auditLog,
            $this->createStub(RateLimiter::class),
            '1.0.0',
            'Test shop',
            $this->createStub(ModuleLogger::class),
            true,
            null,
            new WriteConfirmation($this->repository),
            $required,
            10.0,
            fn (): float => $this->now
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
