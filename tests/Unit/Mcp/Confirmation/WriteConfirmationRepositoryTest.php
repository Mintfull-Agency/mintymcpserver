<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmationRepository;
use PHPUnit\Framework\TestCase;

final class WriteConfirmationRepositoryTest extends TestCase
{
    private \Db $db;

    protected function setUp(): void
    {
        $this->db = new \Db();
    }

    public function testPurgeExpired_DeletesTheRowsExpiredAtThisTime(): void
    {
        (new WriteConfirmationRepository($this->db))->purgeExpired(new \DateTimeImmutable('2026-12-11 10:00:00'));

        self::assertSame('DELETE FROM `' . _DB_PREFIX_ . 'mintymcpserver_write_confirmation` WHERE `expires_at` < \'2026-12-11 10:00:00\'', $this->db->queries[0]);
    }

    public function testAdd_StoresHashesConnectionAndDates(): void
    {
        $now = new \DateTimeImmutable('2026-12-11 10:00:00');

        self::assertTrue((new WriteConfirmationRepository($this->db))->add('th', 'product_delete', 'ah', 1, 5, 9, $now, $now->modify('+600 seconds')));

        self::assertSame([
            'token_hash' => 'th',
            'tool' => 'product_delete',
            'arguments_hash' => 'ah',
            'id_shop' => 1,
            'id_employee' => 5,
            'id_mintymcpserver_token' => 9,
            'used' => 0,
            'expires_at' => '2026-12-11 10:10:00',
            'date_add' => '2026-12-11 10:00:00',
        ], $this->db->inserted[0]['data']);
    }

    public function testFind_ReadsTheRowOfTheHash(): void
    {
        $this->db->row = ['tool' => 't', 'arguments_hash' => 'a', 'id_shop' => '1', 'id_employee' => '5', 'id_mintymcpserver_token' => '9', 'used' => '1', 'expires_at' => '2026-12-11 10:10:00'];

        $row = (new WriteConfirmationRepository($this->db))->find("x' OR '1'='1");

        self::assertNotNull($row);
        self::assertSame(['t', 'a', 1, 5, 9, true], [$row['tool'], $row['arguments_hash'], $row['id_shop'], $row['id_employee'], $row['id_token'], $row['used']]);
        self::assertSame('2026-12-11 10:10:00', $row['expires_at']->format('Y-m-d H:i:s'));
        self::assertStringContainsString("WHERE `token_hash` = 'x\\' OR \\'1\\'=\\'1'", $this->db->queries[0]);
    }

    public function testFind_UnknownHash_ReturnsNull(): void
    {
        self::assertNull((new WriteConfirmationRepository($this->db))->find('th'));
    }

    public function testMarkUsed_IsACompareAndSwapOnUnusedAndUnexpired(): void
    {
        $repository = new WriteConfirmationRepository($this->db);

        self::assertTrue($repository->markUsed('th', new \DateTimeImmutable('2026-12-11 10:05:00')));
        self::assertSame(
            'UPDATE mintymcpserver_write_confirmation {"used":1,"used_at":"2026-12-11 10:05:00"} WHERE `token_hash` = \'th\' AND `used` = 0 AND `expires_at` > \'2026-12-11 10:05:00\'',
            $this->db->queries[0]
        );

        // The other call of a race touches no row.
        $this->db->affectedRows = 0;
        self::assertFalse($repository->markUsed('th', new \DateTimeImmutable('2026-12-11 10:05:00')));
    }
}
