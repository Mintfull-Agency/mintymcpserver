<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\ObjectValidator;
use PHPUnit\Framework\TestCase;

final class ObjectValidatorTest extends TestCase
{
    public function testAssertValid_MissingRequiredAndTooLong_ListsEveryFieldWithArgumentNames(): void
    {
        $object = new class () extends \ObjectModel {
            /** @var array<string, mixed> */
            public static $definition = ['fields' => [
                'name' => ['lang' => true, 'required' => true, 'size' => 5],
                'price' => ['required' => true],
            ]];
            /** @var array<int, string> */
            public $name = [1 => 'far too long'];
            /** @var float|null */
            public $price;
        };

        try {
            ObjectValidator::assertValid($object, ['price' => 'price_tax_excl']);
            self::fail('Validation should fail.');
        } catch (InvalidArgumentsException $e) {
            self::assertSame(['name (fr)' => 'is too long (5 characters maximum, 12 given)', 'price_tax_excl' => 'is required'], $e->fields());
            self::assertStringContainsString('Nothing was saved', (string) $e->hint());
        }
    }

    /**
     * @return iterable<string, array{bool, array<int, string>, array<string, string>}>
     */
    public static function whenActiveProvider(): iterable
    {
        yield 'enabled, with a name' => [true, [1 => 'Summer sale'], []];
        yield 'enabled, no name' => [true, [1 => ''], ['name (fr)' => 'is required']];
        yield 'disabled, no name' => [false, [], []];
    }

    /**
     * @param array<int, string> $name
     * @param array<string, string> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('whenActiveProvider')]
    public function testErrors_NameRequiredWhileActive_FollowsTheActiveFlagWithoutCallingTheRule(bool $active, array $name, array $expected): void
    {
        // PrestaShop 9.2.1 cart rule name: the rule needs the object, the core alone passes it.
        $object = new class () extends \ObjectModel {
            /** @var array<string, mixed> */
            public static $definition = ['fields' => [
                'name' => ['lang' => true, 'validate' => 'defaultLanguageRequiredWhenActive', 'size' => 254],
            ]];
            /** @var array<int, string> */
            public $name = [];
            /** @var bool */
            public $active = true;
        };
        $object->active = $active;
        $object->name = $name;

        self::assertSame($expected, ObjectValidator::errors($object));
    }

    public function testErrors_HtmlNameRequiredWhileActive_StillRefusesScripts(): void
    {
        $object = new class () extends \ObjectModel {
            /** @var array<string, mixed> */
            public static $definition = ['fields' => [
                'name' => ['type' => self::TYPE_HTML, 'lang' => true, 'validate' => 'defaultLanguageRequiredWhenActive', 'size' => 254],
            ]];
            /** @var array<int, string> */
            public $name = [1 => '<script>alert(1)</script>Promo'];
            /** @var bool */
            public $active = true;
        };

        self::assertArrayHasKey('name (fr)', ObjectValidator::errors($object));
    }

    public function testErrors_PartialUpdate_ChecksOnlyTheFieldsAndLanguagesWritten(): void
    {
        $object = new class () extends \ObjectModel {
            /** @var array<string, mixed> */
            public static $definition = ['fields' => [
                'name' => ['lang' => true, 'required' => true, 'size' => 5],
                'price' => ['shop' => true, 'required' => true],
                'reference' => ['size' => 3],
            ]];
            /** @var array<int, string> */
            public $name = [1 => '', 2 => 'Short', 3 => 'far too long'];
            /** @var float|null */
            public $price;
            /** @var string */
            public $reference = 'ABC';
        };

        // Only the second language and the reference are written: the empty default name, the
        // missing shop price and the long third language belong to other fields or languages.
        self::assertSame([], ObjectValidator::errors($object, [], ['name' => [2 => true], 'reference' => true]));
        self::assertSame(['name (fr)' => 'is too long (5 characters maximum, 12 given)'], ObjectValidator::errors($object, [], ['name' => [3 => true]]));
        self::assertSame(['price' => 'is required'], ObjectValidator::errors($object, [], ['price' => true]));
    }

    public function testAssertValid_PartialUpdate_StillChecksTheCommonFieldsNotWritten(): void
    {
        // As ObjectModel::validateFields(): a common field is validated on every update, written
        // or not (an invalid EAN-13 stored by an ERP connector refuses a price change).
        $object = new class () extends \ObjectModel {
            /** @var array<string, mixed> */
            public static $definition = ['fields' => [
                'price' => ['shop' => true, 'required' => true],
                'ean13' => ['validate' => 'isEan13', 'size' => 13],
            ]];
            /** @var float */
            public $price = 12.0;
            /** @var string */
            public $ean13 = 'not-a-barcode';
        };

        try {
            ObjectValidator::assertValid($object, ['price' => 'price_tax_excl'], null, ['price' => true, 'date_upd' => true]);
            self::fail('Validation should fail.');
        } catch (InvalidArgumentsException $e) {
            self::assertSame(['ean13' => 'must be an EAN-13 barcode (up to 13 digits)'], $e->fields());
            self::assertStringContainsString('ean13', $e->getMessage());
        }
    }
}
