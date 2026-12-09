<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\MerchandiseReturnRepository;
use PHPUnit\Framework\TestCase;

/**
 * Multistore: a return is reached through its order, so it is only visible from the shop of that
 * order (or from a shop of a group that shares its orders), as in the back office.
 */
final class MerchandiseReturnRepositoryTest extends TestCase
{
    private \Db $db;

    protected function setUp(): void
    {
        // Shop ids used only here: OrderScope caches the restriction per shop.
        \Shop::$groups = [41 => 41, 42 => 42, 43 => 42];
        \Shop::$sharedOrderGroups = [42 => [42, 43]];
        $this->db = new \Db();
    }

    protected function tearDown(): void
    {
        \Shop::$groups = [];
        \Shop::$sharedOrderGroups = [];
    }

    public function testFind_ReturnOfAnotherShop_IsNotFound(): void
    {
        $this->db->row = false;

        $found = (new MerchandiseReturnRepository($this->db))->find(12, 41, 1);

        self::assertNull($found);
        self::assertStringContainsString('r.`id_order_return` = 12 AND o.`id_shop` IN (41)', $this->db->queries[0]);
    }

    public function testFind_GroupSharingOrders_SeesTheOrdersOfEveryShopOfTheGroup(): void
    {
        $this->db->row = ['id_order_return' => 12, 'id_shop' => 43];

        $found = (new MerchandiseReturnRepository($this->db))->find(12, 42, 1);

        self::assertSame(12, $found['id_order_return'] ?? null);
        self::assertStringContainsString('o.`id_shop` IN (42,43)', $this->db->queries[0]);
    }

    public function testSearch_IsRestrictedToTheOrdersOfTheShop(): void
    {
        (new MerchandiseReturnRepository($this->db))->search([], 41, 1, 20, 0);

        self::assertNotEmpty($this->db->queries);
        foreach ($this->db->queries as $sql) {
            self::assertStringContainsString('o.`id_shop` IN (41)', $sql);
        }
    }

    public function testFeatureFlagState_ReadTwice_QueriesTheDatabaseOnce(): void
    {
        $this->db->rows = [['Tables_in_db' => 'ps_feature_flag']];
        $this->db->value = '1';
        $repository = new MerchandiseReturnRepository($this->db);

        self::assertTrue($repository->featureFlagState());
        self::assertTrue($repository->featureFlagState());
        self::assertCount(2, $this->db->queries);
    }

    public function testCountByState_IsRestrictedToTheOrdersOfTheShop(): void
    {
        (new MerchandiseReturnRepository($this->db))->countByState([], 41);

        self::assertStringContainsString('o.`id_shop` IN (41)', $this->db->queries[0]);
    }
}
