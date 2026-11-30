<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Security\IpMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IpMatcherTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function matchProvider(): iterable
    {
        yield 'exact ipv4' => ['203.0.113.10', '203.0.113.10', true];
        yield 'other ipv4' => ['203.0.113.11', '203.0.113.10', false];
        yield 'ipv4 in /24' => ['198.51.100.42', '198.51.100.0/24', true];
        yield 'ipv4 out of /24' => ['198.51.101.42', '198.51.100.0/24', false];
        yield 'ipv4 in /20' => ['10.0.15.1', '10.0.0.0/20', true];
        yield 'ipv4 out of /20' => ['10.0.16.1', '10.0.0.0/20', false];
        yield 'ipv6 in /32' => ['2001:db8:1::1', '2001:db8::/32', true];
        yield 'ipv6 vs ipv4 rule' => ['2001:db8::1', '10.0.0.0/8', false];
        yield 'garbage ip' => ['not-an-ip', '10.0.0.0/8', false];
        yield 'garbage rule' => ['10.0.0.1', '10.0.0.0/abc', false];
    }

    #[DataProvider('matchProvider')]
    public function testMatches_VariousRules_ReturnsExpected(string $ip, string $rule, bool $expected): void
    {
        self::assertSame($expected, IpMatcher::matches($ip, $rule));
    }

    public function testParseList_MixedSeparators_ReturnsCleanList(): void
    {
        self::assertSame(['1.2.3.4', '10.0.0.0/8', '::1'], IpMatcher::parseList(" 1.2.3.4,10.0.0.0/8\n::1 "));
    }

    public function testIsValidRule_PrefixTooLong_IsRejected(): void
    {
        self::assertFalse(IpMatcher::isValidRule('10.0.0.0/33'));
        self::assertTrue(IpMatcher::isValidRule('2001:db8::/64'));
    }
}
