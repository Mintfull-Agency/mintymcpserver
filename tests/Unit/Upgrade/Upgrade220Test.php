<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Upgrade;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/../../../upgrade/upgrade-2.2.0.php';

if (!defined('_MYSQL_ENGINE_')) {
    // Read by sql/install.php.
    define('_MYSQL_ENGINE_', 'InnoDB');
}

/**
 * A shop already at 2.1.0 (installed from main before the messages to customers) gets their
 * tables here: an edit of upgrade-2.1.0.php would never run on it.
 */
final class Upgrade220Test extends TestCase
{
    protected function tearDown(): void
    {
        \Db::$instance = null;
    }

    public function testUpgrade_ShopAt210_CreatesTheMessageTables(): void
    {
        $db = new \UpgradeTestDb([]);
        \Db::$instance = $db;

        self::assertTrue(\upgrade_module_2_2_0(new \MintyMcpServer()));

        foreach (['mintymcpserver_customer_message', 'mintymcpserver_customer_message_optout', 'mintymcpserver_pb_preview'] as $table) {
            self::assertNotEmpty(
                array_filter($db->queries, static fn (string $sql): bool => str_contains($sql, 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . $table . '`')),
                $table . ' is not created'
            );
        }
    }
}
