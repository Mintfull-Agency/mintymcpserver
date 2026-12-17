<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ProductComment;

use Mintfull\MintyMcpServer\ProductComment\ProductCommentRepository;
use Mintfull\MintyMcpServer\ProductComment\ReviewFilter;
use Mintfull\MintyMcpServer\ProductComment\ReviewStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductCommentRepositoryTest extends TestCase
{
    private \Db $db;

    protected function setUp(): void
    {
        $this->db = new \Db();
    }

    public function testSearch_NoFilter_KeepsTheProductsOfTheShopAndHidesDeletedReviews(): void
    {
        $this->db->row = ['pending' => '2', 'validated' => '5', 'reported' => '1'];

        $result = (new ProductCommentRepository($this->db))->search(new ReviewFilter(), 2, 1, 20, 4);

        [$counts, $select] = $this->db->queries;
        foreach ([$counts, $select] as $sql) {
            self::assertStringContainsString('FROM `ps_product_comment` pc INNER JOIN `ps_product_shop` ps ON (ps.`id_product` = pc.`id_product` AND ps.`id_shop` = 2)', $sql);
            self::assertStringContainsString(' WHERE pc.`deleted` = 0', $sql);
        }
        self::assertStringNotContainsString('COUNT(', $counts);
        self::assertStringContainsString('pl.`id_lang` = 1 AND pl.`id_shop` = 2', $select);
        self::assertStringContainsString('SUBSTRING(pc.`content`, 1, ' . ProductCommentRepository::LIST_CONTENT_LENGTH . ')', $select);
        self::assertStringEndsWith('ORDER BY pc.`id_product_comment` DESC LIMIT 4, 20', $select);
        self::assertSame(['pending' => 2, 'validated' => 5, 'reported' => 1], $result['counts']);
    }

    /**
     * @return iterable<string, array{?ReviewStatus, int}>
     */
    public static function totals(): iterable
    {
        // Reported reviews are pending or validated as well: they are not added again.
        yield 'no status' => [null, 7];
        yield 'pending' => [ReviewStatus::PENDING, 2];
        yield 'validated' => [ReviewStatus::VALIDATED, 5];
        yield 'reported' => [ReviewStatus::REPORTED, 1];
    }

    #[DataProvider('totals')]
    public function testSearch_Total_ComesFromTheCountsPerStatus(?ReviewStatus $status, int $total): void
    {
        $this->db->row = ['pending' => '2', 'validated' => '5', 'reported' => '1'];

        $result = (new ProductCommentRepository($this->db))->search(new ReviewFilter($status), 1, 1, 20, 0);

        self::assertSame($total, $result['total']);
        self::assertCount(2, $this->db->queries);
    }

    public function testSearch_OffsetPastTheTotal_SkipsTheListQuery(): void
    {
        $this->db->row = ['pending' => '2', 'validated' => '5', 'reported' => '1'];

        $result = (new ProductCommentRepository($this->db))->search(new ReviewFilter(ReviewStatus::REPORTED), 1, 1, 20, 1);

        self::assertSame(['total' => 1, 'counts' => ['pending' => 2, 'validated' => 5, 'reported' => 1], 'rows' => []], $result);
        self::assertCount(1, $this->db->queries);
    }

    /**
     * @return iterable<string, array{ReviewStatus, string}>
     */
    public static function statuses(): iterable
    {
        yield 'pending' => [ReviewStatus::PENDING, ' AND pc.`validate` = 0'];
        yield 'validated' => [ReviewStatus::VALIDATED, ' AND pc.`validate` <> 0'];
        yield 'reported' => [ReviewStatus::REPORTED, ' AND EXISTS (SELECT 1 FROM `ps_product_comment_report` r WHERE r.`id_product_comment` = pc.`id_product_comment`)'];
    }

    #[DataProvider('statuses')]
    public function testSearch_Status_IsTurnedIntoItsCondition(ReviewStatus $status, string $condition): void
    {
        $this->db->row = ['pending' => '1', 'validated' => '1', 'reported' => '1'];

        (new ProductCommentRepository($this->db))->search(new ReviewFilter($status), 1, 1, 20, 0);

        self::assertStringNotContainsString($condition, $this->db->queries[0]);
        self::assertStringContainsString($condition, $this->db->queries[1]);
    }

    public function testSearch_EveryFilter_AddsUp(): void
    {
        $this->db->row = ['pending' => '1', 'validated' => '0', 'reported' => '0'];

        (new ProductCommentRepository($this->db))->search(
            new ReviewFilter(null, 12, 1.5, 4.0, '2026-11-01 00:00:00', '2026-11-30 23:59:59'),
            1,
            1,
            20,
            0
        );

        foreach ($this->db->queries as $where) {
            self::assertStringContainsString(' AND pc.`id_product` = 12', $where);
            self::assertStringContainsString(' AND pc.`grade` >= 1.5', $where);
            self::assertMatchesRegularExpression('/ AND pc\.`grade` <= 4(?: |$)/', $where);
            self::assertStringContainsString(" AND pc.`date_add` >= '2026-11-01 00:00:00'", $where);
            self::assertStringContainsString(" AND pc.`date_add` <= '2026-11-30 23:59:59'", $where);
        }
    }

    /**
     * @return iterable<string, array{float, string}>
     */
    public static function grades(): iterable
    {
        yield 'more precise than the shown grade' => [4.334, '4.334'];
        yield 'six decimals' => [4.3333333, '4.333333'];
        yield 'whole number' => [3.0, '3'];
        yield 'zero' => [0.0, '0'];
    }

    #[DataProvider('grades')]
    public function testSearch_GradeMin_KeepsItsPrecision(float $grade, string $literal): void
    {
        $this->db->row = ['pending' => '1', 'validated' => '0', 'reported' => '0'];

        (new ProductCommentRepository($this->db))->search(new ReviewFilter(null, null, $grade), 1, 1, 20, 0);

        foreach ($this->db->queries as $sql) {
            self::assertMatchesRegularExpression('/ AND pc\.`grade` >= ' . preg_quote($literal, '/') . '(?: |$)/', $sql);
        }
    }

    public function testCountByStatus_LeavesTheStatusFilterOutAndCountsEachStatus(): void
    {
        $this->db->row = ['pending' => '2', 'validated' => '5', 'reported' => '1'];

        $counts = (new ProductCommentRepository($this->db))->countByStatus(new ReviewFilter(ReviewStatus::PENDING, 7), 1);

        self::assertSame(['pending' => 2, 'validated' => 5, 'reported' => 1], $counts);
        self::assertStringNotContainsString(' AND pc.`validate` = 0', $this->db->queries[0]);
        self::assertStringContainsString('pc.`id_product` = 7', $this->db->queries[0]);
    }

    public function testCountByStatus_NoReview_GivesZeros(): void
    {
        $this->db->row = ['pending' => null, 'validated' => null, 'reported' => null];

        self::assertSame(['pending' => 0, 'validated' => 0, 'reported' => 0], (new ProductCommentRepository($this->db))->countByStatus(new ReviewFilter(), 1));
    }

    public function testFind_ReviewOfAProductOutsideTheShop_IsNotFound(): void
    {
        $this->db->row = false;

        self::assertNull((new ProductCommentRepository($this->db))->find(9, 2, 1));
        self::assertStringContainsString('ps.`id_shop` = 2', $this->db->queries[0]);
        self::assertStringContainsString('WHERE pc.`id_product_comment` = 9 AND pc.`deleted` = 0', $this->db->queries[0]);
    }

    public function testDelete_RemovesTheRowsThatReferenceTheReviewFirstInOneTransaction(): void
    {
        self::assertTrue((new ProductCommentRepository($this->db))->delete(9));

        self::assertSame([
            'START TRANSACTION',
            'DELETE product_comment_grade WHERE `id_product_comment` = 9',
            'DELETE product_comment_report WHERE `id_product_comment` = 9',
            'DELETE product_comment_usefulness WHERE `id_product_comment` = 9',
            'DELETE product_comment WHERE `id_product_comment` = 9',
            'COMMIT',
        ], $this->db->queries);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function failingStatements(): iterable
    {
        yield 'grades' => ['DELETE product_comment_grade'];
        yield 'reports' => ['DELETE product_comment_report'];
        yield 'votes' => ['DELETE product_comment_usefulness'];
        yield 'the review itself' => ['DELETE product_comment WHERE'];
        yield 'commit' => ['COMMIT'];
    }

    #[DataProvider('failingStatements')]
    public function testDelete_AStatementFails_RollsBackAndReportsIt(string $statement): void
    {
        $this->db->failOn = $statement;

        self::assertFalse((new ProductCommentRepository($this->db))->delete(9));

        self::assertStringStartsWith($statement, $this->db->queries[count($this->db->queries) - 2]);
        self::assertSame('ROLLBACK', $this->db->queries[count($this->db->queries) - 1]);
    }

    public function testDelete_AStatementThrows_RollsBackAndLetsTheErrorThrough(): void
    {
        $this->db->failOn = 'DELETE product_comment WHERE';
        $this->db->throwOnFailure = true;

        try {
            (new ProductCommentRepository($this->db))->delete(9);
            self::fail('The database error should go through.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('SQL error', $e->getMessage());
        }
        self::assertSame('ROLLBACK', $this->db->queries[count($this->db->queries) - 1]);
    }

    public function testDelete_NoTransaction_DeletesNothing(): void
    {
        $this->db->failOn = 'START TRANSACTION';

        self::assertFalse((new ProductCommentRepository($this->db))->delete(9));
        self::assertSame(['START TRANSACTION'], $this->db->queries);
    }
}
