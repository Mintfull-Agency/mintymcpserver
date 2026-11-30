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
}
