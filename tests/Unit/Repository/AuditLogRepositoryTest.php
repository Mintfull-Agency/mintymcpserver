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
        return new AuditLogRepository($this->db, new ModuleLogger());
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

    public function testCountRecentForEmployee_Statuses_FilteredOnToolEmployeeAndWindow(): void
    {
        $this->db->value = '2';

        $count = $this->repository()->countRecentForEmployee('oauth.test_email', 7, 60, ['ok', 'error']);

        self::assertSame(2, $count);
        self::assertStringContainsString("`tool` = 'oauth.test_email' AND `id_employee` = 7 AND `date_add` > DATE_SUB(NOW(), INTERVAL 60 SECOND) AND `status` IN ('ok', 'error')", $this->db->queries[0]);
    }
}
