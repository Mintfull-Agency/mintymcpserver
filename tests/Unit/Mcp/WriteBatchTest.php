<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\History\BatchRevert;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeJournal;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeSet;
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
 * dry run by default, one change set per item, one audit row per item, stops at the time budget
 * and at the rate limit.
 */
final class WriteBatchTest extends TestCase
{
    /** Product id whose handler refuses the write (object-level permission). */
    private const FORBIDDEN_ID = 13;
    /** Product id whose change set the history keeps but cannot undo. */
    private const NOT_UNDOABLE_ID = 7;

    /** @var list<AuditEntry> */
    private array $audited = [];

    /** @var list<array{tool: string, arguments: array<string, mixed>}> */
    private array $ran = [];

    /** @var list<ChangeRecording|null> recording active while each handler ran */
    private array $recordingsSeen = [];

    /** @var list<array{tool: string, succeeded: bool, id: int|null}> */
    private array $finished = [];

    /** @var array<int, int> change set id => product id written in it */
    private array $productOfSet = [];

    private int $lastProduct = 0;

    /** @var int how many isExceeded() calls answer false before the limit is reached */
    private int $rateBudget = PHP_INT_MAX;

    private int $rateChecks = 0;

    /** When set, the rate limiter counts the audit rows like the real one, up to this limit. */
    private ?int $countingLimit = null;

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

    public function testMaxItems_FitsInOneBatchRevert(): void
    {
        self::assertGreaterThanOrEqual(WriteBatch::MAX_ITEMS, BatchRevert::MAX_CHANGES, 'changes_revert_batch must take every change id of one write batch.');
    }

    public function testRunBatch_MoreThanTheCap_IsRefusedWithoutRunningAnything(): void
    {
        $items = array_map(static fn (int $id): array => ['id' => $id], range(101, 101 + WriteBatch::MAX_ITEMS));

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
        self::assertCount(WriteBatch::MAX_ITEMS, $response['structuredContent']['change_ids']);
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
        $response = $this->batch(['name' => 'product_delete', 'items' => [['id' => 1]], 'dry_run' => false]);

        self::assertSame('unknown_tool', $response['structuredContent']['error']['code']);
        self::assertSame([], $this->ran);
    }

    public function testRunBatch_OneItemRefusedForRights_TheOthersStillRun(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => self::FORBIDDEN_ID], ['id' => 3]], 'dry_run' => false]);

        self::assertFalse($response['isError']);
        $answer = $response['structuredContent'];
        self::assertSame(['items' => 3, 'ok' => 2, 'failed' => 1, 'not_run' => 0], $answer['summary']);
        self::assertTrue($answer['items'][0]['ok']);
        self::assertFalse($answer['items'][1]['ok']);
        self::assertSame('permission_denied', $answer['items'][1]['error']['code']);
        self::assertTrue($answer['items'][2]['ok'], 'A failing item does not stop the batch.');
        self::assertSame([1, self::FORBIDDEN_ID, 3], array_map(static fn (array $run): int => (int) $run['arguments']['id'], $this->ran));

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
        self::assertArrayNotHasKey('change_ids', $answer);
        self::assertArrayNotHasKey('change_id', $answer['items'][0]);
        self::assertSame([null, null], array_column($this->finished, 'id'), 'A dry run saves no change set.');
        self::assertStringContainsString('Nothing was changed', $answer['next_step']);
        self::assertStringContainsString('do not add up', $answer['next_step']);
        // Items audited as previews, then one row for the batch: the only one the rate limit counts.
        self::assertSame(
            [['product_update', AuditEntry::STATUS_PREVIEW], ['product_update', AuditEntry::STATUS_PREVIEW], [CompactToolList::BATCH_TOOL, AuditEntry::STATUS_OK]],
            array_map(static fn (AuditEntry $entry): array => [$entry->tool, $entry->status], $this->audited)
        );
        self::assertSame(1, $this->rateChecks, 'Only the batch call is checked against the limit of calls.');
    }

    public function testRunBatch_PreviewSearchAndConfirmedRunOf30Items_FitTheDefaultRateLimit(): void
    {
        $this->countingLimit = 60;
        $items = array_map(static fn (int $id): array => ['id' => $id], range(101, 100 + WriteBatch::MAX_ITEMS));

        $preview = $this->batch(['name' => 'product_update', 'items' => $items]);
        $this->audited[] = new AuditEntry(1, 1, 1, CompactToolList::SEARCH_TOOL, AuditEntry::STATUS_OK, null, null, 1, null);
        $run = $this->batch(['name' => 'product_update', 'items' => $items, 'dry_run' => false]);

        self::assertSame(WriteBatch::MAX_ITEMS, $preview['structuredContent']['summary']['ok']);
        self::assertSame(WriteBatch::MAX_ITEMS, $run['structuredContent']['summary']['ok']);
        self::assertArrayNotHasKey('not_run', $run['structuredContent']);
        self::assertSame(32, $this->countedRows(), '1 for the preview, 1 for the search, 30 for the run.');
        self::assertSame(WriteBatch::MAX_ITEMS, $this->previewedRows());
    }

    public function testRunBatch_DryRunWhereEveryItemFails_CountsOnceAndLeavesRoomForTheRun(): void
    {
        $this->countingLimit = 60;
        $forbidden = array_fill(0, WriteBatch::MAX_ITEMS, ['id' => self::FORBIDDEN_ID]);
        $items = array_map(static fn (int $id): array => ['id' => $id], range(101, 100 + WriteBatch::MAX_ITEMS));

        $failed = $this->batch(['name' => 'product_update', 'items' => $forbidden]);

        self::assertTrue($failed['isError']);
        self::assertSame(WriteBatch::MAX_ITEMS, $failed['structuredContent']['summary']['failed']);
        self::assertSame(1, $this->countedRows(), 'The dry run counts as one call, failed items included.');
        self::assertSame(WriteBatch::MAX_ITEMS, $this->previewedRows());
        self::assertSame(AuditEntry::STATUS_PREVIEW_DENIED, $this->audited[0]->status, 'The log still tells a refusal.');

        $fixed = $this->batch(['name' => 'product_update', 'items' => $items]);
        $run = $this->batch(['name' => 'product_update', 'items' => $items, 'dry_run' => false]);

        self::assertSame(WriteBatch::MAX_ITEMS, $fixed['structuredContent']['summary']['ok']);
        self::assertSame(WriteBatch::MAX_ITEMS, $run['structuredContent']['summary']['ok'], 'The confirmed run is not cut by the failed dry run.');
    }

    public function testRunBatch_DryRunsInALoop_StopAtThePreviewLimit(): void
    {
        $this->countingLimit = 40;
        $items = array_map(static fn (int $id): array => ['id' => $id], range(101, 100 + WriteBatch::MAX_ITEMS));

        $this->batch(['name' => 'product_update', 'items' => $items]);
        $second = $this->batch(['name' => 'product_update', 'items' => $items])['structuredContent'];
        $third = $this->batch(['name' => 'product_update', 'items' => $items])['structuredContent'];

        self::assertCount(40, $this->ran, 'The tool never runs more often per minute than the limit, dry run included.');
        self::assertSame(['items' => 30, 'ok' => 10, 'failed' => 0, 'not_run' => 20], $second['summary']);
        self::assertSame(WriteBatch::NOT_RUN_RATE_LIMITED, $second['not_run']['reason']);
        self::assertSame(range(11, 30), $second['not_run']['positions']);
        self::assertSame(30, $third['summary']['not_run'], 'The first item of a dry run is checked too.');
        self::assertSame(3, $this->countedRows(), 'A dry run stopped by its cap still counts as one call.');
        self::assertCount(2, array_filter($this->audited, static fn (AuditEntry $entry): bool => AuditEntry::STATUS_PREVIEW_LIMITED === $entry->status));
    }

    public function testRunBatch_DryRun_ToolWithoutDryRun_ChecksOnlyAndNeverRunsTheTool(): void
    {
        $response = $this->batch(['name' => 'product_toggle', 'items' => [['id' => 1], ['id' => 'abc'], []], 'dry_run' => true]);

        $answer = $response['structuredContent'];
        self::assertSame(WriteBatch::MODE_CHECK_ONLY, $answer['mode']);
        self::assertSame([], $this->ran, 'A tool without dry_run never runs in a dry run.');
        self::assertSame([], $this->finished, 'Nothing is recorded in the history.');
        self::assertTrue($answer['items'][0]['result']['checked']);
        self::assertFalse($answer['items'][0]['result']['ran']);
        self::assertSame('invalid_argument', $answer['items'][1]['error']['code']);
        self::assertStringContainsString('"id" must be of type integer', $answer['items'][1]['error']['message']);
        self::assertStringContainsString('"id" is required', $answer['items'][2]['error']['message']);
        self::assertSame(['items' => 3, 'ok' => 1, 'failed' => 2, 'not_run' => 0], $answer['summary']);
        self::assertStringContainsString('offers no dry run', $answer['next_step']);
        self::assertStringContainsString('Only the declared rights of the tool and its argument schema', $answer['next_step']);
        self::assertStringContainsString('run only on the real call', $answer['next_step']);
        self::assertCount(4, $this->audited);
        self::assertSame(AuditEntry::STATUS_PREVIEW, $this->audited[0]->status, 'A check is not a successful write.');
        self::assertStringContainsString('only the declared rights and the schema were checked', (string) $this->audited[0]->message);
        self::assertSame([AuditEntry::STATUS_PREVIEW_INVALID, AuditEntry::STATUS_PREVIEW_INVALID], [$this->audited[1]->status, $this->audited[2]->status]);
        self::assertSame(CompactToolList::BATCH_TOOL, $this->audited[3]->tool);
    }

    public function testRunBatch_CheckOnly_NullForOptionalArgumentsAndNullableRequiredOnes(): void
    {
        $response = $this->batch(['name' => 'product_note', 'items' => [
            ['id' => 1, 'note' => null, 'position' => null],
            ['id' => null, 'note' => 'x'],
            ['id' => 2],
        ]]);

        $items = $response['structuredContent']['items'];
        self::assertTrue($items[0]['ok'], 'An optional argument sent as null is absent, a required nullable one accepts null.');
        self::assertFalse($items[1]['ok']);
        self::assertStringContainsString('"id" is required', $items[1]['error']['message']);
        self::assertFalse($items[2]['ok']);
        self::assertStringContainsString('"note" is required', $items[2]['error']['message'], 'Required nullable: null is fine, absent is not.');
    }

    public function testRunBatch_ItemSettingDryRun_IsRefused(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => 2, 'dry_run' => false]], 'dry_run' => true]);

        self::assertSame('invalid_argument', $response['structuredContent']['error']['code']);
        self::assertStringContainsString('Item 2 sets dry_run', $response['structuredContent']['error']['message']);
        self::assertSame([], $this->ran);
    }

    public function testRunBatch_RealRun_EachItemIsItsOwnChangeSet(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => self::FORBIDDEN_ID], ['id' => 3]], 'dry_run' => false]);

        // Each item records its own writes, as a direct call: one recording per handler.
        self::assertCount(3, $this->recordingsSeen);
        self::assertNotNull($this->recordingsSeen[0]);
        self::assertNotSame($this->recordingsSeen[0], $this->recordingsSeen[1]);
        self::assertNotSame($this->recordingsSeen[1], $this->recordingsSeen[2]);
        self::assertSame([
            ['tool' => 'product_update', 'succeeded' => true, 'id' => 1],
            ['tool' => 'product_update', 'succeeded' => false, 'id' => 2],
            ['tool' => 'product_update', 'succeeded' => true, 'id' => 3],
        ], $this->finished);

        $answer = $response['structuredContent'];
        self::assertSame([1, 2, 3], $answer['change_ids']);
        self::assertSame(1, $answer['items'][0]['change_id']);
        self::assertTrue($answer['items'][0]['undoable']);
        self::assertSame(2, $answer['items'][1]['change_id'], 'A failed item keeps the change set of what it saved.');
        self::assertStringContainsString('changes_revert_batch with change_ids [1, 2, 3]', $answer['next_step']);
    }

    public function testRunBatch_ItemNotUndoable_IsNeverPromisedAnUndo(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => self::NOT_UNDOABLE_ID]], 'dry_run' => false]);

        $answer = $response['structuredContent'];
        self::assertSame([1, 2], $answer['change_ids']);
        self::assertTrue($answer['items'][0]['undoable']);
        self::assertFalse($answer['items'][1]['undoable']);
        self::assertSame(ChangeSet::NOTE_TRUNCATED, $answer['items'][1]['undo_blocker']);
        self::assertStringContainsString('changes_revert_batch with change_ids [1]', $answer['next_step']);
        self::assertStringContainsString('cannot be undone from the history: item 2 (change 2: ' . ChangeSet::NOTE_TRUNCATED . ')', $answer['next_step']);
    }

    public function testRunBatch_TimeBudgetReached_ReturnsTheRestAsNotRun(): void
    {
        // Each read of the clock moves it 6 seconds: with a 13 s budget, the third item is not started.
        $now = 0.0;
        $clock = static function () use (&$now): float {
            $now += 6.0;

            return $now;
        };

        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]], 'dry_run' => false], timeBudget: 13.0, clock: $clock);

        $answer = $response['structuredContent'];
        self::assertSame([1, 2], array_map(static fn (array $run): int => (int) $run['arguments']['id'], $this->ran));
        self::assertSame(['items' => 4, 'ok' => 2, 'failed' => 0, 'not_run' => 2], $answer['summary']);
        self::assertSame(WriteBatch::NOT_RUN_TIME_BUDGET, $answer['not_run']['reason']);
        self::assertSame([3, 4], $answer['not_run']['positions']);
        self::assertArrayNotHasKey('items', $answer['not_run'], 'Positions only: the answer stays bounded.');
        self::assertStringContainsString('call ' . CompactToolList::BATCH_TOOL . ' again with the items at the positions of not_run', $answer['next_step']);
        self::assertCount(2, $this->audited, 'The items not run leave no audit row.');
    }

    public function testRunBatch_SlowItem_IsNotStartedWithoutTimeForAnotherAsLong(): void
    {
        // Items of 4 seconds and a 10 s budget: at 8 s, a third one would end at 12 s.
        $now = -4.0;
        $clock = static function () use (&$now): float {
            return $now += 4.0;
        };

        $answer = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => 2], ['id' => 3]], 'dry_run' => false], timeBudget: 10.0, clock: $clock)['structuredContent'];

        self::assertCount(2, $this->ran);
        self::assertSame([3], $answer['not_run']['positions']);
    }

    public function testRunBatch_TimeSpentBeforeTheBatch_CountsInTheBudget(): void
    {
        $arguments = ['name' => 'product_update', 'items' => [['id' => 1], ['id' => 2]], 'dry_run' => false];
        $clock = static fn (): float => 100.0;

        $late = $this->batch($arguments, timeBudget: 10.0, clock: $clock, requestStartedAt: 89.0)['structuredContent'];
        self::assertCount(1, $this->ran, 'The budget was already spent: only the first item runs.');
        self::assertSame(['items' => 2, 'ok' => 1, 'failed' => 0, 'not_run' => 1], $late['summary']);
        self::assertSame(WriteBatch::NOT_RUN_TIME_BUDGET, $late['not_run']['reason']);
        self::assertSame([2], $late['not_run']['positions']);

        $retry = $this->batch(['items' => [['id' => 2]]] + $arguments, timeBudget: 10.0, clock: $clock, requestStartedAt: 89.0)['structuredContent'];
        self::assertArrayNotHasKey('not_run', $retry, 'Sending the rest again always makes progress.');

        $this->ran = [];
        $inTime = $this->batch($arguments, timeBudget: 10.0, clock: $clock, requestStartedAt: 95.0)['structuredContent'];
        self::assertCount(2, $this->ran);
        self::assertArrayNotHasKey('not_run', $inTime);
    }

    public function testRunBatch_Undoable_IsReadOnceEveryItemIsSavedWhileAllVersionsAreKept(): void
    {
        $this->batch(['name' => 'product_update', 'items' => array_fill(0, 5, ['id' => 1]), 'dry_run' => false]);

        self::assertSame(array_fill(0, 5, 5), $this->savedWhenRead, 'The five items were saved before the first read.');
        self::assertSame([true, false], $this->versionsHeld);
    }

    public function testRunBatch_RateLimitReachedMidBatch_StopsThereWithoutCountingTheRest(): void
    {
        // The batch check and the check of item 2 pass; item 3 is refused.
        $this->rateBudget = 2;

        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4], ['id' => 5]], 'dry_run' => false]);

        $answer = $response['structuredContent'];
        self::assertSame([1, 2], array_map(static fn (array $run): int => (int) $run['arguments']['id'], $this->ran));
        self::assertSame(3, $this->rateChecks, 'No rate-limit count for the items after the refused one.');
        self::assertSame(WriteBatch::NOT_RUN_RATE_LIMITED, $answer['not_run']['reason']);
        self::assertSame([3, 4, 5], $answer['not_run']['positions']);
        self::assertSame(['items' => 5, 'ok' => 2, 'failed' => 0, 'not_run' => 3], $answer['summary']);
        // Two items run, one rate-limited row for item 3, nothing for 4 and 5.
        self::assertSame([AuditEntry::STATUS_OK, AuditEntry::STATUS_OK, AuditEntry::STATUS_RATE_LIMITED], array_map(static fn (AuditEntry $entry): string => $entry->status, $this->audited));
        self::assertStringContainsString('rate limit reached', $answer['next_step']);
    }

    public function testRunBatch_LargeResults_AreReplacedByTheirSize(): void
    {
        $response = $this->batch(['name' => 'product_describe', 'items' => [['id' => 1], ['id' => 2], ['id' => 3]], 'dry_run' => false]);

        $answer = $response['structuredContent'];
        self::assertGreaterThan(0, $answer['results_truncated']);
        self::assertLessThanOrEqual(WriteBatch::MAX_ANSWER_BYTES, strlen((string) json_encode($answer['items'])));
        $truncated = array_values(array_filter($answer['items'], static fn (array $item): bool => true === ($item['result']['truncated'] ?? false)));
        self::assertNotEmpty($truncated);
        self::assertGreaterThan(100_000, $truncated[0]['result']['bytes']);
        foreach ($answer['items'] as $item) {
            self::assertTrue($item['ok']);
            self::assertIsInt($item['change_id'], 'Change ids are never cut.');
        }
        self::assertStringContainsString('too large', $answer['next_step']);
    }

    public function testRunBatch_EveryItemFails_IsAnError(): void
    {
        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => self::FORBIDDEN_ID]], 'dry_run' => false]);

        self::assertTrue($response['isError']);
        self::assertSame(0, $response['structuredContent']['summary']['ok']);
    }

    public function testRunBatch_RateLimited_IsRefusedBeforeAnyItem(): void
    {
        $this->rateBudget = 0;

        $response = $this->batch(['name' => 'product_update', 'items' => [['id' => 1]], 'dry_run' => false]);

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
        // Optional arguments sent as null are absent, as Args::has() reads them.
        self::assertNull(WriteBatch::schemaProblem(['id' => 1, 'price' => null, 'active' => null, 'ids' => null], $tool));
        self::assertSame('Argument "id" is required.', WriteBatch::schemaProblem(['id' => null], $tool));
    }

    public function testTimeBudget_HalfOfMaxExecutionTimeWithinBounds(): void
    {
        self::assertSame(WriteBatch::MAX_TIME_BUDGET, WriteBatch::timeBudget(0));
        self::assertSame(5.0, WriteBatch::timeBudget(4));
        self::assertSame(15.0, WriteBatch::timeBudget(30));
        self::assertSame(WriteBatch::MAX_TIME_BUDGET, WriteBatch::timeBudget(300));
    }

    /**
     * Called by the fake journal: a change set is saved for each real write, none for a dry run.
     */
    public function finished(string $tool, bool $succeeded): ?int
    {
        $wrote = [] !== $this->ran && true !== ($this->ran[array_key_last($this->ran)]['arguments']['dry_run'] ?? null);
        $id = $wrote ? count(array_filter($this->finished, static fn (array $entry): bool => null !== $entry['id'])) + 1 : null;
        $this->finished[] = ['tool' => $tool, 'succeeded' => $succeeded, 'id' => $id];
        if (null !== $id) {
            $this->productOfSet[$id] = $this->lastProduct;
        }

        return $id;
    }

    /** @var list<int> change sets saved each time the server asked whether one can be undone */
    private array $savedWhenRead = [];

    /** @var list<bool> */
    public array $versionsHeld = [];

    public function blockerOf(int $idSet): ?string
    {
        $this->savedWhenRead[] = count($this->productOfSet);

        return self::NOT_UNDOABLE_ID === ($this->productOfSet[$idSet] ?? null) ? ChangeSet::NOTE_TRUNCATED : null;
    }

    public function rateLimitReached(): bool
    {
        if (null !== $this->countingLimit) {
            ++$this->rateChecks;

            return $this->countedRows() >= $this->countingLimit;
        }

        return $this->rateChecks++ >= $this->rateBudget;
    }

    /**
     * Audit rows the rate limit counts as calls, as AuditLogRepository::countRecentForToken().
     */
    private function countedRows(): int
    {
        return count($this->audited) - $this->previewedRows();
    }

    /**
     * Audit rows the rate limit counts as previews, as AuditLogRepository::countRecentPreviewsForToken().
     */
    private function previewedRows(): int
    {
        return count(array_filter($this->audited, static fn (AuditEntry $entry): bool => in_array($entry->status, AuditEntry::PREVIEW_STATUS_OF, true)));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function batch(array $arguments, float $timeBudget = WriteBatch::MAX_TIME_BUDGET, ?\Closure $clock = null, ?float $requestStartedAt = null): array
    {
        $response = $this->server($timeBudget, $clock, $requestStartedAt)->handleMessage(
            $this->request('tools/call', ['name' => CompactToolList::BATCH_TOOL, 'arguments' => $arguments]),
            $this->context()
        );
        self::assertIsArray($response);

        return $response['result'];
    }

    private function server(float $timeBudget = WriteBatch::MAX_TIME_BUDGET, ?\Closure $clock = null, ?float $requestStartedAt = null): McpServer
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
                $this->lastProduct = $id;
                if (self::FORBIDDEN_ID === $id) {
                    throw new ForbiddenException('This product belongs to a shop this connection cannot change.');
                }

                return true === $args->bool('dry_run') ? ['would_update' => $id] : ['updated' => $id];
            },
            readOnly: false
        ));
        $registry->add(new ToolDefinition(
            'product_describe',
            'Write a long description',
            'Returns the long text it saved.',
            ['id' => ['type' => 'integer']],
            ['id'],
            Capability::PRODUCTS_UPDATE,
            function (Args $args): array {
                $this->ran[] = ['tool' => 'product_describe', 'arguments' => $args->all()];

                return ['id' => $args->requireInt('id'), 'description' => str_repeat('x', 120_000)];
            },
            readOnly: false
        ));
        $registry->add(new ToolDefinition(
            'product_note',
            'Set the note of a product',
            'No dry run; the note is required but may be null (?string $note).',
            ['id' => ['type' => 'integer'], 'note' => ['type' => ['string', 'null']], 'position' => ['type' => 'integer']],
            ['id', 'note'],
            Capability::PRODUCTS_UPDATE,
            function (Args $args): array {
                $this->ran[] = ['tool' => 'product_note', 'arguments' => $args->all()];

                return [];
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
        $rateLimiter->method('isExceeded')->willReturnCallback(fn (): bool => $this->rateLimitReached());
        $rateLimiter->method('isPreviewExceeded')->willReturnCallback(fn (): bool => null !== $this->countingLimit && $this->previewedRows() >= $this->countingLimit);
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

                return $this->test->finished($recording->tool, $succeeded);
            }

            public function keepingAllVersions(\Closure $batch): mixed
            {
                $this->test->versionsHeld[] = true;
                $result = $batch();
                $this->test->versionsHeld[] = false;

                return $result;
            }

            public function undoBlocker(int $idShop, int $idSet): ?string
            {
                return $this->test->blockerOf($idSet);
            }

            public function linkLog(?int $idSet, ?int $idLog): void
            {
            }
        };

        return new McpServer($registry, $auditLog, $rateLimiter, '1.0.0', 'Test shop', $logger, true, $journal, batchTimeBudget: $timeBudget, clock: $clock, requestStartedAt: $requestStartedAt);
    }

    private function context(): AuthContext
    {
        $effective = [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE];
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
