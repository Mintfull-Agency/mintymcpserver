<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Repository;

use Mintfull\MintyMcpServer\Repository\OrderRepository;
use PHPUnit\Framework\TestCase;

final class OrderRepositoryTest extends TestCase
{
    public function testSearch_VoucherFilter_AddedToCountAndPage(): void
    {
        $db = new \Db();

        (new OrderRepository($db))->search(['id_cart_rule' => 42, 'valid' => true], 1, 1, 50, 0, 'date_desc');

        self::assertCount(2, $db->queries);
        foreach ($db->queries as $sql) {
            self::assertStringContainsString(
                'AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'order_cart_rule` ocr WHERE ocr.`id_order` = o.`id_order` AND ocr.`id_cart_rule` = 42 AND ocr.`deleted` = 0)',
                $sql
            );
        }
    }

    public function testSearch_NoVoucherFilter_DoesNotReadTheVouchers(): void
    {
        $db = new \Db();

        (new OrderRepository($db))->search(['id_cart_rule' => null], 1, 1, 50, 0, 'date_desc');

        self::assertCount(2, $db->queries);
        foreach ($db->queries as $sql) {
            self::assertStringNotContainsString('order_cart_rule', $sql);
        }
    }
}
