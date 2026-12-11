<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Order\OrderCreationKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderCreationKeysTest extends TestCase
{
    private const NOW = 1_765_000_000;

    public function testClaim_NewKey_PurgesExpiredKeysAndReservesIt(): void
    {
        $db = new \Db();

        self::assertNull((new OrderCreationKeys($db))->claim(1, 4, 'order-42', 'hash', self::NOW));

        self::assertStringContainsString('DELETE FROM', $db->queries[0]);
        self::assertStringContainsString(date('Y-m-d H:i:s', self::NOW - OrderCreationKeys::LIFETIME), $db->queries[0]);
        $row = $db->inserted[0]['data'];
        self::assertSame(OrderCreationKeys::TABLE, $db->inserted[0]['table']);
        self::assertSame([1, 4, 'hash'], [$row['id_shop'], $row['id_employee'], $row['request_hash']]);
        self::assertSame(hash('sha256', 'order-42'), $row['key_hash'], 'Only a hash of the key is stored.');
    }

    public function testClaim_KeyOfAFinishedCall_ReturnsItsOrder(): void
    {
        $db = new \Db();
        $db->affectedRows = 0;
        $db->row = ['request_hash' => 'hash', 'id_order' => '31'];

        self::assertSame(31, (new OrderCreationKeys($db))->claim(1, 4, 'order-42', 'hash', self::NOW));
        self::assertStringContainsString("`key_hash` = '" . hash('sha256', 'order-42') . "'", (string) end($db->queries));
        self::assertStringContainsString('`id_employee` = 4', (string) end($db->queries), 'A key belongs to one employee.');
    }

    public function testReplay_SameArgumentsAndFinishedCall_ReturnsTheOrder(): void
    {
        self::assertSame(31, OrderCreationKeys::replay('hash', 31, 'hash'));
    }

    public function testReplay_OtherArguments_IsRefused(): void
    {
        try {
            OrderCreationKeys::replay('hash', 31, 'other');
            self::fail('A key reused for another order must be refused.');
        } catch (ConflictException $e) {
            self::assertSame(['idempotency_key' => 'used for other arguments'], $e->fields());
        }
    }

    public function testReplay_CallNotFinished_IsRefusedWithoutCreatingAnything(): void
    {
        try {
            OrderCreationKeys::replay('hash', null, 'hash');
            self::fail('A key whose call has not finished must be refused.');
        } catch (ConflictException $e) {
            self::assertSame(['idempotency_key' => 'call in progress'], $e->fields());
            self::assertStringContainsString('orders_search', (string) $e->hint());
        }
    }

    public function testCompleteAndRelease_Key_UpdateOrRemoveOnlyItsRow(): void
    {
        $db = new \Db();
        $keys = new OrderCreationKeys($db);

        $keys->complete(1, 4, 'order-42', 31);
        $keys->release(1, 4, 'order-42');

        self::assertStringContainsString('SET `id_order` = 31', $db->queries[0]);
        self::assertStringStartsWith('DELETE FROM', $db->queries[1]);
        self::assertStringEndsWith('AND `id_order` IS NULL', $db->queries[1], 'A key that created an order is never released.');
    }

    public function testCompleteAndRelease_DatabaseError_IsLoggedWithTheIds(): void
    {
        $db = new \Db();
        $db->executeResult = false;
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::exactly(2))->method('error')->with(
            self::stringContains('idempotency key could not be'),
            self::callback(static fn (array $context): bool => 1 === $context['id_shop'] && 4 === $context['id_employee']),
            4
        );
        $keys = new OrderCreationKeys($db, $logger);

        $keys->complete(1, 4, 'order-42', 31);
        $keys->release(1, 4, 'order-42');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validKeys(): iterable
    {
        yield 'uuid' => ['3f2b8c1e-9a4d-4e7f-b6a1-0c5d2e8f9a7b'];
        yield 'short' => ['a'];
        yield 'dots and colons' => ['crm:order.1234'];
        yield '64 characters' => [str_repeat('x', 64)];
    }

    #[DataProvider('validKeys')]
    public function testAssertKey_ValidKey_IsAccepted(string $key): void
    {
        OrderCreationKeys::assertKey($key);

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield '65 characters' => [str_repeat('x', 65)];
        yield 'space' => ['order 42'];
        yield 'quote' => ["order'42"];
    }

    #[DataProvider('invalidKeys')]
    public function testAssertKey_InvalidKey_IsRefused(string $key): void
    {
        $this->expectException(InvalidArgumentsException::class);

        OrderCreationKeys::assertKey($key);
    }

    public function testRequestHash_SameOrOtherArguments_MatchesOnlyTheSame(): void
    {
        $order = ['id_customer' => 3, 'products' => [['id_product' => 12, 'id_product_attribute' => 0, 'quantity' => 2]]];
        $other = ['id_customer' => 3, 'products' => [['id_product' => 12, 'id_product_attribute' => 0, 'quantity' => 3]]];

        self::assertSame(OrderCreationKeys::requestHash($order), OrderCreationKeys::requestHash($order));
        self::assertNotSame(OrderCreationKeys::requestHash($order), OrderCreationKeys::requestHash($other));
    }
}
