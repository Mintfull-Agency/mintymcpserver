<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\OrderIdempotencyRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderIdempotencyRepositoryTest extends TestCase
{
    private const KEY = 'a3f1c0de';
    private const NOW = '2026-12-17 12:00:40 +01:00';

    private \Db $db;
    private string $timezone;

    protected function setUp(): void
    {
        $this->db = new \Db();
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    public function testReserve_NewKey_PurgesTheOldKeysThenInsertsIgnoringDuplicates(): void
    {
        $token = $this->repository()->reserve(1, 5, self::KEY, 'r');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $token);
        self::assertSame($token, $this->db->inserted[0]['data']['token']);

        self::assertStringContainsString('DELETE FROM `' . _DB_PREFIX_ . 'mintymcpserver_order_idempotency` WHERE `date_add` < \'2026-11-17 12:00:40\'', $this->db->queries[0]);
        self::assertSame('INSERT mintymcpserver_order_idempotency', $this->db->queries[1]);
        self::assertSame(['id_shop' => 1, 'id_employee' => 5, 'key_hash' => self::KEY, 'request_hash' => 'r', 'id_cart' => 0, 'id_order' => 0], array_diff_key($this->db->inserted[0]['data'], ['date_add' => true, 'token' => true]));
        self::assertSame('2026-12-17 12:00:40', $this->db->inserted[0]['data']['date_add']);
    }

    public function testReserve_KeyAlreadyHeld_ReturnsNoToken(): void
    {
        // INSERT IGNORE on the primary key: the duplicate touches no row.
        $this->db->affectedRows = 0;

        self::assertNull($this->repository()->reserve(1, 5, self::KEY, 'r'));
    }

    public function testFind_KeyOfTheEmployeeAndShop_ReadsWithinTheRetention(): void
    {
        $this->db->row = ['request_hash' => 'r', 'token' => 't', 'id_cart' => '12', 'id_order' => '0', 'date_add' => '2026-12-17 12:00:00'];

        $entry = $this->repository()->find(1, 5, self::KEY);

        self::assertSame(['request_hash' => 'r', 'token' => 't', 'id_cart' => 12, 'id_order' => 0, 'age_seconds' => 40], $entry);
        self::assertStringContainsString("`id_shop` = 1 AND `id_employee` = 5 AND `key_hash` = '" . self::KEY . "'", $this->db->queries[0]);
        self::assertStringContainsString("`date_add` >= '2026-11-17 12:00:40'", $this->db->queries[0]);
    }

    #[DataProvider('ages')]
    public function testFind_Age_IsMeasuredWithTheClockOfDateAdd(string $now, string $dateAdd, int $expected): void
    {
        $this->db->row = ['request_hash' => 'r', 'token' => 't', 'id_cart' => '0', 'id_order' => '0', 'date_add' => $dateAdd];

        $entry = $this->repository($now)->find(1, 5, self::KEY);

        self::assertSame($expected, $entry['age_seconds'] ?? null);
        self::assertStringNotContainsString('NOW()', $this->db->queries[0]);
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function ages(): iterable
    {
        yield 'just reserved' => ['2026-12-17 12:00:00 +01:00', '2026-12-17 12:00:00', 0];
        yield 'stale' => ['2026-12-17 12:05:01 +01:00', '2026-12-17 12:00:00', 301];
        yield 'clocks moved forward meanwhile' => ['2026-03-29 03:00:10 +02:00', '2026-03-29 01:59:50', 20];
        yield 'reserved in the repeated hour' => ['2026-10-25 02:30:20 +01:00', '2026-10-25 02:30:00', 20];
        // Looks too recent, never too old: the key stays held longer instead of allowing a second order.
        yield 'clocks moved back meanwhile' => ['2026-10-25 02:00:10 +01:00', '2026-10-25 02:59:50', -3580];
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

    private function repository(string $now = self::NOW): OrderIdempotencyRepository
    {
        return new OrderIdempotencyRepository($this->db, static fn (): int => (int) strtotime($now));
    }
}
