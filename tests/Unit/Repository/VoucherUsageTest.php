<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Repository;

use Mintfull\MintyMcpServer\Repository\CartRuleRepository;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Repository\StatsRepository;
use PHPUnit\Framework\TestCase;

/**
 * A voucher removed from an order keeps its line, marked deleted: no tool counts or lists it.
 */
final class VoucherUsageTest extends TestCase
{
    public function testUsageCount_RemovedVoucher_NotCounted(): void
    {
        $db = new \Db();

        (new CartRuleRepository($db))->usageCount(42, 1);

        self::assertCount(1, $db->queries);
        self::assertStringContainsString('ocr.`id_cart_rule` = 42 AND ocr.`deleted` = 0', $db->queries[0]);
    }

    public function testBreakdown_CartRule_RemovedVoucherNotCounted(): void
    {
        $db = new \Db();

        (new StatsRepository($db))->breakdown('cart_rule', '2026-01-01 00:00:00', '2026-01-31 23:59:59', 1, 1);

        self::assertCount(1, $db->queries);
        self::assertStringContainsString('AND ocr.`deleted` = 0 GROUP BY ocr.`id_cart_rule`', $db->queries[0]);
    }

    public function testCartRules_RemovedVoucher_NotListed(): void
    {
        $db = new \Db();

        (new OrderRepository($db))->cartRules(7);

        self::assertCount(1, $db->queries);
        self::assertStringContainsString('ocr.`id_order` = 7 AND ocr.`deleted` = 0', $db->queries[0]);
    }
}
