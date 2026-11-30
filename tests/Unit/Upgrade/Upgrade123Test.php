<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Upgrade;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/../History/fixtures.php';
require_once __DIR__ . '/../../../upgrade/upgrade-1.2.3.php';

final class Upgrade123Test extends TestCase
{
    protected function tearDown(): void
    {
        \Db::$instance = null;
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function provideShops(): iterable
    {
        yield 'blocked: early 1.2.1 build, failed upgrade to 1.2.2' => [[], ['owner_ref', 'former_owner_ref']];
        yield 'sound 1.2.2' => [['owner_ref', 'former_owner_ref'], []];
    }

    /**
     * @param list<string> $columns
     * @param list<string> $added
     */
    #[DataProvider('provideShops')]
    public function testUpgrade_AnyShop_EndsWithBothColumnsAndTheHistoryHooks(array $columns, array $added): void
    {
        $db = new \UpgradeTestDb($columns);
        \Db::$instance = $db;
        $module = new \MintyMcpServer();

        self::assertTrue(\upgrade_module_1_2_3($module));

        $alters = $db->alters();
        self::assertCount(count($added), $alters);
        foreach ($added as $position => $column) {
            self::assertStringContainsString('ADD `' . $column . '`', $alters[$position]);
        }
        self::assertContains(\MintyMcpServer::HISTORY_HOOKS, $module->registered);
    }
}
