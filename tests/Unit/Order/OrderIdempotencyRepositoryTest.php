<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\OrderIdempotencyRepository;
use PHPUnit\Framework\TestCase;

final class OrderIdempotencyRepositoryTest extends TestCase
{
    private const KEY = 'a3f1c0de';

    private \Db $db;

    protected function setUp(): void
    {
        $this->db = new \Db();
    }

    public function testReserve_NewKey_PurgesTheOldKeysThenInsertsIgnoringDuplicates(): void
    {
        $token = $this->repository()->reserve(1, 5, self::KEY, 'r');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $token);
        self::assertSame($token, $this->db->inserted[0]['data']['token']);

        self::assertStringContainsString('DELETE FROM `' . _DB_PREFIX_ . 'mintymcpserver_order_idempotency` WHERE `date_add` < NOW() - INTERVAL 30 DAY', $this->db->queries[0]);
        self::assertSame('INSERT mintymcpserver_order_idempotency', $this->db->queries[1]);
        self::assertSame(['id_shop' => 1, 'id_employee' => 5, 'key_hash' => self::KEY, 'request_hash' => 'r', 'id_cart' => 0, 'id_order' => 0], array_diff_key($this->db->inserted[0]['data'], ['date_add' => true, 'token' => true]));
    }

    public function testReserve_KeyAlreadyHeld_ReturnsNoToken(): void
    {
        // INSERT IGNORE on the primary key: the duplicate touches no row.
        $this->db->affectedRows = 0;

        self::assertNull($this->repository()->reserve(1, 5, self::KEY, 'r'));
    }

    public function testFind_KeyOfTheEmployeeAndShop_ReadsWithinTheRetention(): void
    {
        $this->db->row = ['request_hash' => 'r', 'token' => 't', 'id_cart' => '12', 'id_order' => '0', 'age_seconds' => '40'];

        $entry = $this->repository()->find(1, 5, self::KEY);

        self::assertSame(['request_hash' => 'r', 'token' => 't', 'id_cart' => 12, 'id_order' => 0, 'age_seconds' => 40], $entry);
        self::assertStringContainsString("`id_shop` = 1 AND `id_employee` = 5 AND `key_hash` = '" . self::KEY . "'", $this->db->queries[0]);
        self::assertStringContainsString('`date_add` >= NOW() - INTERVAL 30 DAY', $this->db->queries[0]);
    }

    public function testFind_UnknownKey_ReturnsNull(): void
    {
        self::assertNull($this->repository()->find(1, 5, self::KEY));
    }

    public function testFind_QuoteInTheHash_IsEscaped(): void
    {
        $this->repository()->find(1, 5, "x' OR '1'='1");

        self::assertStringContainsString("`key_hash` = 'x\\' OR \\'1\\'=\\'1'", $this->db->queries[0]);
    }

    public function testRelease_OnlyThisReservationWithoutOrder(): void
    {
        $this->repository()->release(1, 5, self::KEY, 'tok');

        self::assertSame('DELETE mintymcpserver_order_idempotency WHERE `id_shop` = 1 AND `id_employee` = 5 AND `key_hash` = \'' . self::KEY . '\' AND `token` = \'tok\' AND `id_order` = 0', $this->db->queries[0]);
    }

    public function testCompleteAndAttachCart_OnlyTouchTheReservationOfThisCall(): void
    {
        $this->repository()->attachCart(1, 5, self::KEY, 'tok', 12);
        $this->repository()->complete(1, 5, self::KEY, 'tok', 34);

        // A slow call whose reservation was freed and taken by a retry touches no row of the retry.
        self::assertSame('UPDATE mintymcpserver_order_idempotency {"id_cart":12} WHERE `id_shop` = 1 AND `id_employee` = 5 AND `key_hash` = \'' . self::KEY . '\' AND `token` = \'tok\'', $this->db->queries[0]);
        self::assertSame('UPDATE mintymcpserver_order_idempotency {"id_order":34} WHERE `id_shop` = 1 AND `id_employee` = 5 AND `key_hash` = \'' . self::KEY . '\' AND `token` = \'tok\'', $this->db->queries[1]);
    }

    private function repository(): OrderIdempotencyRepository
    {
        return new OrderIdempotencyRepository($this->db);
    }
}
