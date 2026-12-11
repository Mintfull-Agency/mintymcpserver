<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ModuleGuard;

use Mintfull\MintyMcpServer\ModuleGuard\TableColumnsRepository;
use PHPUnit\Framework\TestCase;

final class TableColumnsRepositoryTest extends TestCase
{
    public function testColumns_Tables_ReadFromInformationSchemaWithThePrefix(): void
    {
        $db = new \Db();
        $db->rows = [
            ['table_name' => 'ps_linksmenutop', 'column_name' => 'id_linksmenutop'],
            ['table_name' => 'PS_LINKSMENUTOP', 'column_name' => 'New_Window'],
            ['table_name' => 'ps_other', 'column_name' => 'ignored'],
        ];

        $columns = (new TableColumnsRepository($db))->columns(['linksmenutop', 'linksmenutop_lang']);

        self::assertSame(['linksmenutop' => ['id_linksmenutop', 'new_window']], $columns);
        self::assertCount(1, $db->queries);
        self::assertStringContainsString('information_schema.COLUMNS', $db->queries[0]);
        self::assertStringContainsString("AND TABLE_NAME IN ('ps_linksmenutop','ps_linksmenutop_lang')", $db->queries[0]);
        self::assertStringNotContainsString('LOWER(', $db->queries[0]);
    }

    public function testColumns_NoTable_NoQuery(): void
    {
        $db = new \Db();

        self::assertSame([], (new TableColumnsRepository($db))->columns([]));
        self::assertSame([], $db->queries);
    }
}
