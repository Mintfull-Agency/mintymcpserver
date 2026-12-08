<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerService;

use Mintfull\MintyMcpServer\CustomerService\CustomerThreadRepository;
use Mintfull\MintyMcpServer\CustomerService\ThreadFilter;
use Mintfull\MintyMcpServer\CustomerService\ThreadStatus;
use PHPUnit\Framework\TestCase;

final class CustomerThreadRepositoryTest extends TestCase
{
    public function testConditions_NoFilter_KeepsTheShopOnly(): void
    {
        self::assertSame(' WHERE ct.`id_shop` = 3', CustomerThreadRepository::conditions(new ThreadFilter(), 3, true));
    }

    public function testConditions_EveryFilter_AddsUp(): void
    {
        $where = CustomerThreadRepository::conditions(new ThreadFilter(
            [ThreadStatus::OPEN, ThreadStatus::PENDING2],
            true,
            true,
            2,
            1,
            '2026-11-01 00:00:00',
            '2026-11-30 23:59:59',
            5,
            12,
            'jane@example.test'
        ), 1, true);

        self::assertStringContainsString("ct.`status` IN ('open', 'pending2')", $where);
        self::assertStringContainsString(' AND EXISTS (SELECT 1 FROM `ps_customer_message` mu', $where);
        self::assertStringContainsString('ma.`private` = 0 ORDER BY ma.`date_add` DESC, ma.`id_customer_message` DESC LIMIT 1) = 0', $where);
        self::assertStringContainsString(' AND ct.`id_contact` = 2', $where);
        self::assertStringContainsString(' AND ct.`id_lang` = 1', $where);
        self::assertStringContainsString(" AND ct.`date_upd` >= '2026-11-01 00:00:00'", $where);
        self::assertStringContainsString(" AND ct.`date_upd` <= '2026-11-30 23:59:59'", $where);
        self::assertStringContainsString(' AND ct.`id_customer` = 5', $where);
        self::assertStringContainsString(' AND ct.`id_order` = 12', $where);
        self::assertStringContainsString(" AND ct.`email` = 'jane@example.test'", $where);
    }

    public function testConditions_Negative_FiltersReadAndAnsweredThreads(): void
    {
        $where = CustomerThreadRepository::conditions(new ThreadFilter([], false, false), 1, true);

        self::assertStringContainsString(' AND NOT EXISTS (SELECT 1', $where);
        self::assertStringContainsString('LIMIT 1) > 0', $where);
    }

    public function testConditions_ForTheCountsPerStatus_LeavesTheStatusOut(): void
    {
        $where = CustomerThreadRepository::conditions(new ThreadFilter([ThreadStatus::CLOSED], null, null, 2), 1, false);

        self::assertStringNotContainsString('status', $where);
        self::assertStringContainsString('ct.`id_contact` = 2', $where);
    }

    public function testConditions_Email_IsEscaped(): void
    {
        $where = CustomerThreadRepository::conditions(new ThreadFilter(email: "x'or'1'='1@example.test"), 1, true);

        self::assertStringNotContainsString("x'or", $where);
    }
}
