<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ObjectDiff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures.php';

final class ObjectDiffTest extends TestCase
{
    public function testRead_ProductWithLanguages_KeepsFieldsAndLanguagesWithoutBookkeeping(): void
    {
        $product = FakeShopObjects::product(7, 'Pull', '19.900000');
        $product->passwd = 'secret-hash';

        $state = ObjectDiff::read($product, FakeShopObjects::FIELDS);

        self::assertSame(['price' => '19.900000', 'active' => '1'], $state['fields']);
        self::assertSame(['name' => [1 => 'Pull', 2 => 'Pull EN']], $state['lang']);
    }

    /**
     * @return iterable<string, array{mixed, string|null}>
     */
    public static function provideScalars(): iterable
    {
        yield 'null stays null' => [null, null];
        yield 'true' => [true, '1'];
        yield 'false' => [false, '0'];
        yield 'integer' => [12, '12'];
        yield 'float without trailing zeros' => [19.9, '19.9'];
        yield 'round float' => [20.0, '20'];
        yield 'string as is' => ['19.900000', '19.900000'];
    }

    #[DataProvider('provideScalars')]
    public function testRead_ScalarTypes_AreNormalisedToText(mixed $value, ?string $expected): void
    {
        $product = FakeShopObjects::product(1, 'A', '1');
        $product->price = $value;

        self::assertSame($expected, ObjectDiff::read($product, FakeShopObjects::FIELDS)['fields']['price']);
    }

    public function testDiff_OneFieldAndOneLanguageChanged_KeepsOnlyThem(): void
    {
        $before = ObjectDiff::read(FakeShopObjects::product(7, 'Pull', '19.90'), FakeShopObjects::FIELDS);
        $changed = FakeShopObjects::product(7, 'Pull', '24.90');
        $changed->name[2] = 'Sweater';
        $after = ObjectDiff::read($changed, FakeShopObjects::FIELDS);

        $diff = ObjectDiff::diff($before, $after);

        self::assertSame(['price' => ['before' => '19.90', 'after' => '24.90']], $diff['fields']);
        self::assertSame(['name' => [2 => ['before' => 'Pull EN', 'after' => 'Sweater']]], $diff['lang']);
        self::assertSame(['price', 'name'], ObjectDiff::fieldNames($diff));
    }

    public function testDiff_NothingChanged_IsEmpty(): void
    {
        $state = ObjectDiff::read(FakeShopObjects::product(7, 'Pull', '19.90'), FakeShopObjects::FIELDS);

        self::assertTrue(ObjectDiff::isEmpty(ObjectDiff::diff($state, $state)));
    }

    public function testConflicts_FieldStillHoldsTheChange_NoConflict(): void
    {
        $diff = ['fields' => ['price' => ['before' => '19.90', 'after' => '24.90']], 'lang' => []];
        $current = ObjectDiff::read(FakeShopObjects::product(7, 'Pull', '24.90'), FakeShopObjects::FIELDS);

        self::assertSame([], ObjectDiff::conflicts($diff, $current));
    }

    public function testConflicts_FieldEditedSince_ReportsExpectedAndCurrent(): void
    {
        $diff = [
            'fields' => ['price' => ['before' => '19.90', 'after' => '24.90']],
            'lang' => ['name' => [1 => ['before' => 'Pull', 'after' => 'Pull bleu']]],
        ];
        $current = ObjectDiff::read(FakeShopObjects::product(7, 'Pull rouge', '29.90'), FakeShopObjects::FIELDS);

        self::assertSame([
            ['field' => 'price', 'id_lang' => null, 'expected' => '24.90', 'current' => '29.90'],
            ['field' => 'name', 'id_lang' => 1, 'expected' => 'Pull bleu', 'current' => 'Pull rouge'],
        ], ObjectDiff::conflicts($diff, $current));
    }

    public function testApply_BeforeSide_PutsBackOnlyTheChangedValues(): void
    {
        $product = FakeShopObjects::product(7, 'Pull bleu', '24.90');
        $diff = [
            'fields' => ['price' => ['before' => '19.90', 'after' => '24.90']],
            'lang' => ['name' => [1 => ['before' => 'Pull', 'after' => 'Pull bleu']]],
        ];

        ObjectDiff::apply($product, $diff);

        self::assertSame('19.90', $product->price);
        self::assertSame([1 => 'Pull', 2 => 'Pull bleu EN'], $product->name);
        self::assertSame('1', $product->active);
    }

    public function testFingerprint_SameStateInAnotherOrder_IsTheSame(): void
    {
        $first = ['fields' => ['a' => '1', 'b' => '2'], 'lang' => ['name' => [2 => 'y', 1 => 'x']]];
        $second = ['fields' => ['b' => '2', 'a' => '1'], 'lang' => ['name' => [1 => 'x', 2 => 'y']]];

        self::assertSame(ObjectDiff::fingerprint($first), ObjectDiff::fingerprint($second));
        self::assertNotSame(ObjectDiff::fingerprint($first), ObjectDiff::fingerprint(['fields' => ['a' => '1', 'b' => '3'], 'lang' => []]));
    }
}
