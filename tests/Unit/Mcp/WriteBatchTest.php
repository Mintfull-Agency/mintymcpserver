<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeJournal;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\Compact\CompactToolList;
use Mintfull\MintyMcpServer\Mcp\Compact\WriteBatch;
use Mintfull\MintyMcpServer\Mcp\McpServer;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\DenialReason;
use Mintfull\MintyMcpServer\Security\RateLimiter;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tests\Unit\History\FakeShopObjects;
use PHPUnit\Framework\TestCase;

/**
 * shop_run_write_batch through the MCP server: same checks as shop_run_write_tool for each item,
 * dry run by default, one change set for the whole batch, one audit row per item.
 */
final class WriteBatchTest extends TestCase
{
    /** @var list<AuditEntry> */
    private array $audited = [];

    /** @var list<array{tool: string, arguments: array<string, mixed>}> */
    private array $ran = [];

    /** @var list<ChangeRecording|null> recording active while each handler ran */
    private array $recordingsSeen = [];

    /** @var list<array{tool: string, succeeded: bool}> */
    private array $finished = [];

    /** @var list<array{0: int|null, 1: int|null}> */
    private array $links = [];

    protected function tearDown(): void
    {
        self::assertNull(ChangeCapture::active(), 'No recording may outlive a batch.');
    }

    public function testToolsList_BatchTool_IsAnnotatedAsADestructiveWrite(): void
    {
        $response = $this->server()->handleMessage($this->request('tools/list'), $this->context());

        $tools = array_column($response['result']['tools'], null, 'name');
        $annotations = $tools[CompactToolList::BATCH_TOOL]['annotations'];
        self::assertFalse($annotations['readOnlyHint']);
        self::assertTrue($annotations['destructiveHint']);
        self::assertSame(WriteBatch::MAX_ITEMS, $tools[CompactToolList::BATCH_TOOL]['inputSchema']['properties']['items']['maxItems']);
    }

    public function testRunBatch_MoreThanTheCap_IsRefusedWithoutRunningAnything(): void
    {
        $items = array_map(static fn (int $id): array => ['id' => $id], range(1, WriteBatch::MAX_ITEMS + 1));

        $response = $this->batch(['name' => 'product_update', 'items' => $items, 'dry_run' => false]);

        self::assertTrue($response['isError']);
        self::assertSame('invalid_argument', $response['structuredContent']['error']['code']);
        self::assertStringContainsString('31 given, 30 at most', $response['structuredContent']['error']['message']);
        self::assertSame([], $this->ran);
        self::assertSame([], $this->finished);
        self::assertCount(1, $this->audited);
        self::assertSame(CompactToolList::BATCH_TOOL, $this->audited[0]->tool);
    }

    public function testRunBatch_ExactlyTheCap_IsAccepted(): void
    {
        $items = array_map(static fn (int $id): array => ['id' => $id], range(101, 100 + WriteBatch::MAX_ITEMS));

        $response = $this->batch(['name' => 'product_update', 'items' => $items, 'dry_run' => false]);

        self::assertFalse($response['isError']);
        self::assertSame(WriteBatch::MAX_ITEMS, $response['structuredContent']['summary']['ok']);
    }

    public function testRunBatch_ReadTool_IsRefused(): void
    {
        $response = $this->batch(['name' => 'products_search', 'items' => [['query' => 'mug']]]);

        self::assertTrue($response['isError']);
        self::assertSame('wrong_runner', $response['structuredContent']['error']['code']);
        self::assertStringContainsString(CompactToolList::READ_TOOL, $response['structuredContent']['error']['message']);
        self::assertSame([], $this->ran);
        self::assertSame('products_search', $this->audited[0]->tool);
        self::assertSame(AuditEntry::STATUS_INVALID, $this->audited[0]->status);
    }

    public function testRunBatch_ToolNotVisibleForTheToken_AnswersLikeAnUnknownTool(): void
    {
        $response = $this->batch(['name' => 'product_delete', 'items' => [['id' => 1]], 'dry_run' => false], [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]);

        self::assertSame('unknown_tool', $response['structuredContent']['error']['code']);
        self::assertSame([], $this->ran);
    }

    public function testRunBatch_OneItemRefusedForRights_TheOthersStillRun(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => 13], ['id' => 3]], 'dry_run' => false]);

        self::assertFalse($response['isError']);
        $answer = $response['structuredContent'];
        self::assertSame(['items' => 3, 'ok' => 2, 'failed' => 1], $answer['summary']);
        self::assertTrue($answer['items'][0]['ok']);
        self::assertFalse($answer['items'][1]['ok']);
        self::assertSame('permission_denied', $answer['items'][1]['error']['code']);
        self::assertTrue($answer['items'][2]['ok'], 'A failing item does not stop the batch.');
        self::assertSame([1, 13, 3], array_map(static fn (array $run): int => (int) $run['arguments']['id'], $this->ran));

        // One audit row per item, under the name of the tool, each naming the batch.
        self::assertCount(3, $this->audited);
        self::assertSame(['product_update', 'product_update', 'product_update'], array_map(static fn (AuditEntry $entry): string => $entry->tool, $this->audited));
        self::assertSame([AuditEntry::STATUS_OK, AuditEntry::STATUS_DENIED, AuditEntry::STATUS_OK], array_map(static fn (AuditEntry $entry): string => $entry->status, $this->audited));
        self::assertMatchesRegularExpression('/^Batch ([0-9a-f]{8}) item 1\/3$/', (string) $this->audited[0]->message);
        preg_match('/^Batch ([0-9a-f]{8})/', (string) $this->audited[0]->message, $reference);
        self::assertStringStartsWith('Batch ' . $reference[1] . ' item 2/3: ', (string) $this->audited[1]->message);
        self::assertStringStartsWith('Batch ' . $reference[1] . ' item 3/3', (string) $this->audited[2]->message);
    }

    public function testRunBatch_DryRunByDefault_ToolWithDryRun_PreviewsEveryItemWithoutWriting(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => 2]]]);

        $answer = $response['structuredContent'];
        self::assertSame(WriteBatch::MODE_DRY_RUN, $answer['mode']);
        self::assertTrue($answer['dry_run']);
        self::assertSame([true, true], array_map(static fn (array $run): bool => $run['arguments']['dry_run'], $this->ran), 'Every item runs as a dry run.');
        self::assertSame(['would_update' => 1], $answer['items'][0]['result']);
        self::assertArrayNotHasKey('change_id', $answer);
        self::assertSame([['tool' => 'product_update', 'succeeded' => true]], $this->finished);
        self::assertStringContainsString('Nothing was changed', $answer['next_step']);
    }

    public function testRunBatch_DryRun_ToolWithoutDryRun_ChecksOnlyAndNeverRunsTheTool(): void
    {
        $response = $this->batch(['name' => 'product_toggle', 'items' => [['id' => 1], ['id' => 'abc'], []], 'dry_run' => true]);

        $answer = $response['structuredContent'];
        self::assertSame(WriteBatch::MODE_CHECK_ONLY, $answer['mode']);
        self::assertSame([], $this->ran, 'A tool without dry_run never runs in a dry run.');
        self::assertSame([], $this->finished, 'Nothing is recorded in the history.');
        self::assertSame(['checked' => true, 'ran' => false], $answer['items'][0]['result']);
        self::assertSame('invalid_argument', $answer['items'][1]['error']['code']);
        self::assertStringContainsString('"id" must be of type integer', $answer['items'][1]['error']['message']);
        self::assertStringContainsString('"id" is required', $answer['items'][2]['error']['message']);
        self::assertSame(['items' => 3, 'ok' => 1, 'failed' => 2], $answer['summary']);
        self::assertStringContainsString('offers no dry run', $answer['next_step']);
        self::assertCount(3, $this->audited);
    }

    public function testRunBatch_ItemSettingDryRun_IsRefused(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => 2, 'dry_run' => false]], 'dry_run' => true]);

        self::assertSame('invalid_argument', $response['structuredContent']['error']['code']);
        self::assertStringContainsString('Item 2 sets dry_run', $response['structuredContent']['error']['message']);
        self::assertSame([], $this->ran);
    }

    public function testRunBatch_RealRun_AllItemsLandInOneChangeSet(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => 13], ['id' => 3]], 'dry_run' => false]);

        self::assertSame([['tool' => 'product_update', 'succeeded' => false]], $this->finished, 'One change set, finished once, failed since one item failed.');
        self::assertCount(3, $this->recordingsSeen);
        self::assertNotNull($this->recordingsSeen[0]);
        self::assertSame($this->recordingsSeen[0], $this->recordingsSeen[1]);
        self::assertSame($this->recordingsSeen[0], $this->recordingsSeen[2]);
        self::assertSame(42, $response['structuredContent']['change_id']);
        self::assertStringContainsString('change_revert with change_id 42', $response['structuredContent']['next_step']);
        // The change set points to the audit row of the first item that went through.
        self::assertSame([[42, 1]], $this->links);
        foreach ($response['structuredContent']['items'] as $item) {
            if ($item['ok']) {
                self::assertIsArray($item['result']);
            }
        }
    }

    public function testRunBatch_EveryItemFails_IsAnError(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 13]], 'dry_run' => false]);

        self::assertTrue($response['isError']);
        self::assertSame(0, $response['structuredContent']['summary']['ok']);
    }

    public function testRunBatch_RateLimited_IsRefusedBeforeAnyItem(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1]], 'dry_run' => false], rateLimited: true);

        self::assertSame('rate_limited', $response['structuredContent']['error']['code']);
        self::assertSame([], $this->ran);
        self::assertSame(CompactToolList::BATCH_TOOL, $this->audited[0]->tool);
    }

    public function testRunBatch_MalformedArguments_AreRefused(): void
    {
        foreach ([
            ['items' => [['id' => 1]]],
            ['name' => 'product_update', 'items' => []],
            ['name' => 'product_update', 'items' => ['id' => 1]],
            ['name' => 'product_update', 'items' => [[1, 2]]],
            ['name' => 'product_update', 'items' => [['id' => 1]], 'dry_run' => 'no'],
            ['name' => 'product_update', 'items' => [['id' => 1]], 'arguments' => []],
        ] as $arguments) {
            $response = $this->batch($arguments);
            self::assertSame('invalid_argument', $response['structuredContent']['error']['code'], (string) json_encode($arguments));
        }
        self::assertSame([], $this->ran);
    }

    public function testSchemaProblem_ReadsTypesAsLenientlyAsArgs(): void
    {
        $tool = new ToolDefinition('x_update', 'T', 'D', [
            'id' => ['type' => 'integer'],
            'price' => ['type' => 'number'],
            'active' => ['type' => 'boolean'],
            'ids' => ['type' => 'array'],
            'name' => ['type' => ['string', 'null']],
        ], ['id'], Capability::PRODUCTS_UPDATE, static fn (): array => [], readOnly: false);

        self::assertNull(WriteBatch::schemaProblem(['id' => '12', 'price' => '9.90', 'active' => 'yes', 'ids' => [1, 2], 'name' => null], $tool));
        self::assertNotNull(WriteBatch::schemaProblem(['id' => 1.5], $tool));
        self::assertNotNull(WriteBatch::schemaProblem(['id' => 1, 'ids' => ['a' => 1]], $tool));
        self::assertNotNull(WriteBatch::schemaProblem(['price' => 1], $tool));
    }

    public function finished(string $tool, bool $succeeded): void
    {
        $this->finished[] = ['tool' => $tool, 'succeeded' => $succeeded];
    }

    public function linked(?int $idSet, ?int $idLog): void
    {
        // ChangeJournal::linkLog() ignores a call without change set (the items of a batch).
        if (null !== $idSet) {
            $this->links[] = [$idSet, $idLog];
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<Capability> $effective
     *
     * @return array<string, mixed>
     */
    private function batch(array $arguments, array $effective = [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE], bool $rateLimited = false): array
    {
        $response = $this->server($rateLimited)->handleMessage(
            $this->request('tools/call', ['name' => CompactToolList::BATCH_TOOL, 'arguments' => $arguments]),
            $this->context($effective)
        );
        self::assertIsArray($response);

        return $response['result'];
    }

    private function server(bool $rateLimited = false): McpServer
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('shop_get_context', 'Context', 'Always visible', [], [], null, static fn (): array => ['ok' => true]));
        $registry->add(new ToolDefinition(
            'products_search',
            'Search products',
            'Find products.',
            ['query' => ['type' => 'string']],
            [],
            Capability::PRODUCTS_READ,
            function (Args $args): array {
                $this->ran[] = ['tool' => 'products_search', 'arguments' => $args->all()];

                return [];
            }
        ));
        $registry->add(new ToolDefinition(
            'product_update',
            'Update a product',
            'Change one product.',
            ['id' => ['type' => 'integer'], 'dry_run' => ['type' => 'boolean']],
            ['id'],
            Capability::PRODUCTS_UPDATE,
            function (Args $args): array {
                $this->ran[] = ['tool' => 'product_update', 'arguments' => $args->all()];
                $this->recordingsSeen[] = ChangeCapture::active();
                $id = $args->requireInt('id');
                if (13 === $id) {
                    throw new ForbiddenException('This product belongs to a shop this connection cannot change.');
                }

                return true === $args->bool('dry_run') ? ['would_update' => $id] : ['updated' => $id];
            },
            readOnly: false
        ));
        $registry->add(new ToolDefinition(
            'product_toggle',
            'Enable or disable a product',
            'No dry run.',
            ['id' => ['type' => 'integer']],
            ['id'],
            Capability::PRODUCTS_UPDATE,
            function (Args $args): array {
                $this->ran[] = ['tool' => 'product_toggle', 'arguments' => $args->all()];

                return ['toggled' => $args->requireInt('id')];
            },
            readOnly: false
        ));
        $registry->add(new ToolDefinition(
            'product_delete',
            'Delete a product',
            'Delete one product.',
            ['id' => ['type' => 'integer']],
            [],
            Capability::PRODUCTS_DELETE,
            function (Args $args): array {
                $this->ran[] = ['tool' => 'product_delete', 'arguments' => $args->all()];

                return [];
            },
            readOnly: false,
            destructive: true
        ));

        $nextLog = 0;
        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->method('add')->willReturnCallback(function (AuditEntry $entry) use (&$nextLog): int {
            $this->audited[] = $entry;

            return ++$nextLog;
        });
        $rateLimiter = $this->createStub(RateLimiter::class);
        $rateLimiter->method('isExceeded')->willReturn($rateLimited);
        $logger = $this->createStub(ModuleLogger::class);

        $journal = new class (new ChangeStore(new \Db()), new FakeShopObjects(), $logger, $this) extends ChangeJournal {
            public function __construct(ChangeStore $store, FakeShopObjects $shop, ModuleLogger $logger, private readonly WriteBatchTest $test)
            {
                parent::__construct($store, $shop, $logger);
            }

            public function finish(?ChangeRecording $recording, AuthContext $context, bool $succeeded): ?int
            {
                if (null === $recording) {
                    return null;
                }
                ChangeCapture::end($recording);
                $this->test->finished($recording->tool, $succeeded);

                // A dry run writes nothing: no change set, as ChangeStore::save() does for no records.
                return $recording->records() === [] && !$this->test->wroteForReal() ? null : 42;
            }

            public function linkLog(?int $idSet, ?int $idLog): void
            {
                $this->test->linked($idSet, $idLog);
            }
        };

        return new McpServer($registry, $auditLog, $rateLimiter, '1.0.0', 'Test shop', $logger, true, $journal);
    }

    /**
     * Whether a handler ran without dry_run: the fake handlers write nothing to record, so the
     * fake journal answers a change set for real runs only.
     */
    public function wroteForReal(): bool
    {
        foreach ($this->ran as $run) {
            if (true !== ($run['arguments']['dry_run'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Capability> $effective
     */
    private function context(array $effective = [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE]): AuthContext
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
