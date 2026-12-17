<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Repository;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuditLogRepositoryTest extends TestCase
{
    private \Db $db;

    protected function setUp(): void
    {
        $this->db = new \Db();
    }

    private function repository(): AuditLogRepository
    {
        return new AuditLogRepository($this->db, new ModuleLogger(), static fn (): int => (int) strtotime('2026-12-17 12:00:30'));
    }

    public function testSearch_ToolFilter_EscapedAndAddedToCountAndPage(): void
    {
        $this->repository()->search(3, 7, 'ok', 2, 50, "order_get' OR 1=1 -- ");

        self::assertCount(2, $this->db->queries);
        foreach ($this->db->queries as $sql) {
            self::assertStringContainsString("l.`id_shop` = 3 AND l.`id_employee` = 7 AND l.`status` IN ('ok') AND l.`tool` = 'order_get\\' OR 1=1 -- '", $sql);
        }
        self::assertStringEndsWith('LIMIT 50, 50', $this->db->queries[1]);
    }

    public function testCountRecentForToken_LeavesOutTheItemsOfABatchDryRun(): void
    {
        $this->db->value = '4';

        self::assertSame(4, $this->repository()->countRecentForToken(9, 60));
        self::assertStringContainsString('`id_mintymcpserver_token` = 9', $this->db->queries[0]);
        self::assertStringContainsString("`status` NOT IN ('preview', 'preview_denied', 'preview_invalid', 'preview_error', 'preview_limited')", $this->db->queries[0]);
    }

    public function testCountRecentPreviewsForToken_CountsTheItemsWhateverTheirOutcome(): void
    {
        $this->db->value = '7';

        self::assertSame(7, $this->repository()->countRecentPreviewsForToken(9, 60));
        self::assertStringContainsString('`id_mintymcpserver_token` = 9', $this->db->queries[0]);
        self::assertStringContainsString("`status` IN ('preview', 'preview_denied', 'preview_invalid', 'preview_error', 'preview_limited')", $this->db->queries[0]);
    }

    #[DataProvider('statusFilters')]
    public function testSearch_StatusFilter_AlsoFindsTheDryRunItemsWithThatOutcome(string $status, string $expected): void
    {
        $this->repository()->search(3, null, $status, 1, 50);

        self::assertCount(2, $this->db->queries);
        foreach ($this->db->queries as $sql) {
            self::assertStringContainsString('l.`status` IN ' . $expected, $sql);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function statusFilters(): iterable
    {
        yield 'done calls only' => ['ok', "('ok')"];
        yield 'refused' => ['denied', "('denied', 'preview_denied')"];
        yield 'invalid' => ['invalid', "('invalid', 'preview_invalid')"];
        yield 'error' => ['error', "('error', 'preview_error')"];
        yield 'limit reached' => ['rate_limited', "('rate_limited', 'preview_limited')"];
        yield 'every dry run item' => ['preview', "('preview', 'preview_denied', 'preview_invalid', 'preview_error', 'preview_limited')"];
        yield 'unknown status, escaped' => ["x' OR 1=1", "('x\\' OR 1=1')"];
    }

    public function testPreviewStatuses_FitTheStatusColumn(): void
    {
        foreach (AuditEntry::PREVIEW_STATUS_OF as $status) {
            self::assertLessThanOrEqual(16, strlen($status), $status);
        }
    }

    public function testSearch_NoToolFilter_NoToolCondition(): void
    {
        $this->repository()->search(3, null, '', 1, 50);

        self::assertStringNotContainsString('`tool`', $this->db->queries[0]);
        self::assertStringNotContainsString('id_employee` =', $this->db->queries[0]);
    }

    public function testToolNames_EmployeeScope_DistinctNamesOfTheShopOnly(): void
    {
        $this->db->rows = [['tool' => 'order_get'], ['tool' => ''], ['tool' => 'products_search']];

        $names = $this->repository()->toolNames(3, 7);

        self::assertSame(['order_get', 'products_search'], $names);
        self::assertStringContainsString('SELECT DISTINCT l.`tool`', $this->db->queries[0]);
        self::assertStringContainsString('WHERE l.`id_shop` = 3 AND l.`id_employee` = 7', $this->db->queries[0]);
        self::assertStringEndsWith('LIMIT ' . AuditLogRepository::MAX_TOOL_NAMES, $this->db->queries[0]);
    }

    /**
     * @param \Closure(AuditLogRepository): mixed $call
     */
    #[DataProvider('windows')]
    public function testWindow_UsesTheClockOfPhpLikeDateAdd(\Closure $call, string $expected): void
    {
        $call($this->repository());

        self::assertStringContainsString($expected, $this->db->queries[0]);
        self::assertStringNotContainsString('NOW()', $this->db->queries[0]);
    }

    /**
     * @return iterable<string, array{\Closure(AuditLogRepository): mixed, string}>
     */
    public static function windows(): iterable
    {
        yield 'calls of a token' => [static fn (AuditLogRepository $log): int => $log->countRecentForToken(9, 60), "`date_add` > '2026-12-17 11:59:30'"];
        yield 'dry run items of a token' => [static fn (AuditLogRepository $log): int => $log->countRecentPreviewsForToken(9, 60), "`date_add` > '2026-12-17 11:59:30'"];
        yield 'login attempts' => [static fn (AuditLogRepository $log): int => $log->countRecent('oauth.login', 'denied', '192.0.2.1', null, 900), "`date_add` > '2026-12-17 11:45:30'"];
        yield 'actions of an employee' => [static fn (AuditLogRepository $log): int => $log->countRecentForEmployee('oauth.test_email', 7, 60), "`date_add` > '2026-12-17 11:59:30'"];
        yield 'retention' => [static function (AuditLogRepository $log): void {
            $log->purgeOlderThan(30);
        }, "`date_add` < '2026-11-17 12:00:30'"];
        yield 'retention, one day at least' => [static function (AuditLogRepository $log): void {
            $log->purgeOlderThan(0);
        }, "`date_add` < '2026-12-16 12:00:30'"];
    }

    public function testCountRecentForEmployee_Statuses_FilteredOnToolEmployeeAndWindow(): void
    {
        $this->db->value = '2';

        $count = $this->repository()->countRecentForEmployee('oauth.test_email', 7, 60, ['ok', 'error']);

        self::assertSame(2, $count);
        self::assertStringContainsString("`tool` = 'oauth.test_email' AND `id_employee` = 7 AND `date_add` > '2026-12-17 11:59:30' AND `status` IN ('ok', 'error')", $this->db->queries[0]);
    }
}
