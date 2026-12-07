<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Admin;

use Mintfull\MintyMcpServer\Controller\Admin\RequestInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * The stub ParameterBag is the Symfony 4.4 one of PrestaShop 8: all() ignores a key.
 */
final class RequestInputTest extends TestCase
{
    public function testArrayField_CheckedBoxes_ReturnsOnlyThatField(): void
    {
        $bag = new ParameterBag(['scopes' => ['read', 'write'], 'profiles' => ['2'], 'name' => 'Claude']);

        self::assertSame(['read', 'write'], RequestInput::arrayField($bag, 'scopes'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function notAnArrayProvider(): iterable
    {
        yield 'absent (no box checked)' => [['name' => 'Claude']];
        yield 'a string' => [['scopes' => 'read']];
        yield 'null' => [['scopes' => null]];
        yield 'empty bag' => [[]];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('notAnArrayProvider')]
    public function testArrayField_NotAnArray_ReturnsEmpty(array $parameters): void
    {
        self::assertSame([], RequestInput::arrayField(new ParameterBag($parameters), 'scopes'));
    }

    public function testArrayField_KeyedValues_KeepsTheirKeys(): void
    {
        $bag = new ParameterBag(['capabilities' => ['products' => 'read', 'orders' => 'write']]);

        self::assertSame(['products' => 'read', 'orders' => 'write'], RequestInput::arrayField($bag, 'capabilities'));
    }
}
