<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Upgrade;

use PHPUnit\Framework\TestCase;

if (!defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '9.2.0');
}
require_once __DIR__ . '/../History/fixtures.php';
require_once __DIR__ . '/../../../upgrade/upgrade-1.2.1.php';

final class Upgrade121Test extends TestCase
{
    public function testFillOwners_KeptRows_GetTheirCustomerFromTheObjectsStillInTheShop(): void
    {
        $db = new \Db();
        $db->rows = [['object_type' => 'HistoryTestOwnedObject'], ['object_type' => 'CartRule'], ['object_type' => 'Bad`Name']];

        self::assertTrue(\mintymcpserver_1_2_1_fill_owners($db, 'ps_mintymcpserver_change'));

        $queries = $db->queries;
        self::assertStringContainsString("SET `owner_ref` = `object_ref` WHERE `owner_ref` = '' AND `object_type` = 'Customer'", $queries[0]);
        $joins = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'INNER JOIN')));
        self::assertCount(1, $joins, 'Only a class whose definition has id_customer is joined.');
        self::assertStringContainsString('INNER JOIN `ps_history_owned_object` o ON (o.`id_history_owned_object` = c.`object_id`)', $joins[0]);
        self::assertStringContainsString("c.`object_type` = 'HistoryTestOwnedObject' AND o.`id_customer` > 0", $joins[0]);
    }
}
