<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Admin;

use Mintfull\MintyMcpServer\Admin\ReturnRoute;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReturnRouteTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideReturnValues(): iterable
    {
        yield 'connections page' => ['tokens', 'mintymcpserver_tokens'];
        yield 'settings page' => ['settings', 'mintymcpserver_settings'];
        yield 'missing' => [null, 'mintymcpserver_settings'];
        yield 'another route of the back office' => ['admin_orders_index', 'mintymcpserver_settings'];
        yield 'absolute URL' => ['https://evil.example/phish', 'mintymcpserver_settings'];
        yield 'protocol-relative URL' => ['//evil.example', 'mintymcpserver_settings'];
        yield 'route name itself' => ['mintymcpserver_tokens', 'mintymcpserver_settings'];
        yield 'array from the form' => [['tokens'], 'mintymcpserver_settings'];
        yield 'case changed' => ['Tokens', 'mintymcpserver_settings'];
    }

    #[DataProvider('provideReturnValues')]
    public function testResolve_RequestedPage_OnlyListedPagesAreFollowed(mixed $returnTo, string $expected): void
    {
        self::assertSame($expected, ReturnRoute::resolve($returnTo));
    }
}
