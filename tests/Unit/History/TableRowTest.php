<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\CoreTables;
use Mintfull\MintyMcpServer\History\TableRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TableRowTest extends TestCase
{
    public function testKey_FullPrimaryKey_IsNormalizedInTheOrderOfTheKey(): void
    {
        self::assertSame(
            ['id_video' => '3', 'id_product' => '12'],
            TableRow::key(['id_product' => 12, 'id_video' => '3'], ['id_video', 'id_product'])
        );
    }

    /**
     * @return iterable<string, array{0: array<mixed>}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'one column missing' => [['id_video' => 3]];
        yield 'one column too many' => [['id_video' => 3, 'id_product' => 12, 'id_shop' => 1]];
        yield 'another column' => [['id_video' => 3, 'id_shop' => 12]];
        yield 'empty value' => [['id_video' => 3, 'id_product' => '']];
        yield 'null value' => [['id_video' => 3, 'id_product' => null]];
        yield 'float value' => [['id_video' => 3, 'id_product' => 1.5]];
        yield 'boolean value' => [['id_video' => 3, 'id_product' => true]];
        yield 'too long' => [['id_video' => 3, 'id_product' => str_repeat('a', 192)]];
    }

    /**
     * @param array<mixed> $key
     */
    #[DataProvider('invalidKeys')]
    public function testKey_NotExactlyThePrimaryKey_IsRefused(array $key): void
    {
        self::assertNull(TableRow::key($key, ['id_video', 'id_product']));
    }

    public function testKey_TableWithoutPrimaryKey_IsRefused(): void
    {
        self::assertNull(TableRow::key([], []));
    }

    public function testRef_SingleIntegerKey_ReadsAsAnObjectRef(): void
    {
        self::assertSame('Table:cpl_video:12', TableRow::ref('cpl_video', ['id_video' => '12']));
        self::assertSame(12, TableRow::objectId(['id_video' => '12']));
    }

    public function testRef_CompositeOrTextKey_NamesEveryColumnUnambiguously(): void
    {
        self::assertSame('Table:cpl_video_product:id_video=3;id_product=12', TableRow::ref('cpl_video_product', ['id_video' => '3', 'id_product' => '12']));
        self::assertSame('Table:cpl_setting:name=a%3Bb%3Dc', TableRow::ref('cpl_setting', ['name' => 'a;b=c']));
        self::assertSame(0, TableRow::objectId(['id_video' => '3', 'id_product' => '12']));
        self::assertSame(0, TableRow::objectId(['code' => '007']));
    }

    public function testRef_KeysTooLongThatDifferAtTheEnd_StayApart(): void
    {
        $long = str_repeat('a', 150);
        $first = TableRow::ref('cpl_video_product', ['id_video' => $long, 'id_product' => $long . 'b']);
        $second = TableRow::ref('cpl_video_product', ['id_video' => $long, 'id_product' => $long . 'c']);

        self::assertSame(191, mb_strlen($first));
        self::assertNotSame($first, $second);
        $record = new ChangeRecord(ChangeOperation::ROW_UPDATE, 'Table:cpl_video_product', 0, '', ['table' => 'cpl_video_product', 'key' => ['id_video' => $long, 'id_product' => $long . 'b']]);
        self::assertSame($first, $record->objectRef());
    }

    public function testIsPlainKey_NumbersOnly(): void
    {
        self::assertTrue(TableRow::isPlainKey(['id_video' => '3', 'id_product' => 12]));
        self::assertFalse(TableRow::isPlainKey(['email' => 'jane@example.com']));
        self::assertTrue(TableRow::isPlainLabel('id_video 3, id_product 12'));
        self::assertFalse(TableRow::isPlainLabel('email jane@example.com'));
    }

    public function testObjectRef_RowRecord_UsesItsWholeKey(): void
    {
        $record = new ChangeRecord(ChangeOperation::ROW_UPDATE, 'Table:cpl_video_product', 0, 'id_video 3, id_product 12', [
            'table' => 'cpl_video_product',
            'key' => ['id_video' => '3', 'id_product' => '12'],
            'columns' => ['position' => ['before' => '1', 'after' => '2']],
        ]);

        self::assertSame('Table:cpl_video_product:id_video=3;id_product=12', $record->objectRef());
        self::assertSame(['position'], $record->changedFields());
    }

    public function testDiff_DatesAndCredentialsChanged_AreNotTracked(): void
    {
        $diff = TableRow::diff(
            ['id_video' => '1', 'position' => '1', 'date_upd' => '2026-12-01', 'token' => 'a', 'api_key' => 'x'],
            ['id_video' => '1', 'position' => '3', 'date_upd' => '2026-12-30', 'token' => 'b', 'api_key' => 'y']
        );

        self::assertSame(['position' => ['before' => '1', 'after' => '3']], $diff);
    }

    public function testDiff_NullAndEmptyString_AreDifferentValues(): void
    {
        self::assertSame(['title' => ['before' => null, 'after' => '']], TableRow::diff(['title' => null], ['title' => '']));
    }

    public function testConflicts_OnlyTheColumnsTheChangeWrote_AreCompared(): void
    {
        $diff = ['position' => ['before' => '1', 'after' => '3']];

        self::assertSame([], TableRow::conflicts($diff, ['position' => '3', 'title' => 'edited since']));
        self::assertSame(
            [['field' => 'position', 'id_lang' => null, 'expected' => '3', 'current' => '4']],
            TableRow::conflicts($diff, ['position' => '4'])
        );
    }

    public function testFingerprint_IgnoresDatesAndColumnOrder(): void
    {
        self::assertSame(
            TableRow::fingerprint(['a' => '1', 'b' => '2', 'date_upd' => '2026-12-01']),
            TableRow::fingerprint(['b' => '2', 'a' => '1', 'date_upd' => '2026-12-30'])
        );
        self::assertNotSame(TableRow::fingerprint(['a' => '1']), TableRow::fingerprint(['a' => '2']));
    }

    public function testSecrets_OnlyCredentialColumnsHoldingAValue(): void
    {
        self::assertSame(['secure_key'], TableRow::secrets(['secure_key' => 'abc', 'token' => '', 'api_key' => null, 'title' => 'Hello']));
    }

    public function testOwnerAndShop_ReadFromTheirColumns(): void
    {
        self::assertSame('Customer:42', TableRow::owner(['id_customer' => '42']));
        self::assertSame('', TableRow::owner(['id_customer' => '0']));
        self::assertSame(2, TableRow::shop(['id_shop' => '2']));
        self::assertNull(TableRow::shop(['id_shop' => '0']));
        self::assertNull(TableRow::shop([]));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function tables(): iterable
    {
        yield 'product' => ['product', true];
        yield 'product_lang' => ['product_lang', true];
        yield 'configuration' => ['configuration', true];
        yield 'module_shop' => ['module_shop', true];
        yield 'shipment (PrestaShop 9.2)' => ['shipment', true];
        yield 'table of this module' => ['mintymcpserver_change', true];
        yield 'upper case core table' => ['Product', true];
        yield 'module table' => ['cpl_video', false];
        yield 'module table named like a core one' => ['product_video', false];
    }

    #[DataProvider('tables')]
    public function testIsCore_TablesOfPrestaShopAndOfThisModule(string $table, bool $core): void
    {
        self::assertSame($core, CoreTables::isCore($table));
    }
}
