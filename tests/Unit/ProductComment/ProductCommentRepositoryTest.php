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
        $this->db->value = 3;

        $result = (new ProductCommentRepository($this->db))->search(new ReviewFilter(), 2, 1, 20, 40);

        self::assertSame(3, $result['total']);
        [$count, $select] = $this->db->queries;
        foreach ([$count, $select] as $sql) {
            self::assertStringContainsString('FROM `ps_product_comment` pc INNER JOIN `ps_product_shop` ps ON (ps.`id_product` = pc.`id_product` AND ps.`id_shop` = 2)', $sql);
            self::assertStringContainsString(' WHERE pc.`deleted` = 0', $sql);
        }
        self::assertStringContainsString('pl.`id_lang` = 1 AND pl.`id_shop` = 2', $select);
        self::assertStringContainsString('SUBSTRING(pc.`content`, 1, ' . ProductCommentRepository::LIST_CONTENT_LENGTH . ')', $select);
        self::assertStringEndsWith('ORDER BY pc.`date_add` DESC, pc.`id_product_comment` DESC LIMIT 40, 20', $select);
    }

    /**
     * @return iterable<string, array{ReviewStatus, string}>
     */
    public static function statuses(): iterable
    {
        yield 'pending' => [ReviewStatus::PENDING, ' AND pc.`validate` = 0'];
        yield 'validated' => [ReviewStatus::VALIDATED, ' AND pc.`validate` = 1'];
        yield 'reported' => [ReviewStatus::REPORTED, ' AND EXISTS (SELECT 1 FROM `ps_product_comment_report` r WHERE r.`id_product_comment` = pc.`id_product_comment`)'];
    }

    #[DataProvider('statuses')]
    public function testSearch_Status_IsTurnedIntoItsCondition(ReviewStatus $status, string $condition): void
    {
        (new ProductCommentRepository($this->db))->search(new ReviewFilter($status), 1, 1, 20, 0);

        self::assertStringContainsString($condition, $this->db->queries[0]);
    }

    public function testSearch_EveryFilter_AddsUp(): void
    {
        (new ProductCommentRepository($this->db))->search(
            new ReviewFilter(null, 12, 1.5, 4.0, '2026-11-01 00:00:00', '2026-11-30 23:59:59'),
            1,
            1,
            20,
            0
        );

        $where = $this->db->queries[0];
        self::assertStringContainsString(' AND pc.`id_product` = 12', $where);
        self::assertStringContainsString(' AND pc.`grade` >= 1.50', $where);
        self::assertStringContainsString(' AND pc.`grade` <= 4.00', $where);
        self::assertStringContainsString(" AND pc.`date_add` >= '2026-11-01 00:00:00'", $where);
        self::assertStringContainsString(" AND pc.`date_add` <= '2026-11-30 23:59:59'", $where);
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

    public function testDelete_RemovesTheRowsThatReferenceTheReviewFirst(): void
    {
        self::assertTrue((new ProductCommentRepository($this->db))->delete(9));

        self::assertSame([
            'DELETE product_comment_grade WHERE `id_product_comment` = 9',
            'DELETE product_comment_report WHERE `id_product_comment` = 9',
            'DELETE product_comment_usefulness WHERE `id_product_comment` = 9',
            'DELETE product_comment WHERE `id_product_comment` = 9',
        ], $this->db->queries);
    }
}
