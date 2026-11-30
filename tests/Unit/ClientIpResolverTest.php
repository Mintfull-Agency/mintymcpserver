<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Security\ClientIpResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientIpResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string, list<string>, string}>
     */
    public static function resolveProvider(): iterable
    {
        yield 'no trusted proxy: private peer and forged header ignored' => ['10.0.0.5', '203.0.113.10', [], '10.0.0.5'];
        yield 'loopback peer not trusted' => ['127.0.0.1', '203.0.113.10', ['10.0.0.0/8'], '127.0.0.1'];
        yield 'trusted ingress: rightmost untrusted hop' => ['10.0.0.5', '203.0.113.10, 198.51.100.7', ['10.0.0.0/8'], '198.51.100.7'];
        yield 'trusted chain of proxies is skipped' => ['10.0.0.5', '198.51.100.7, 10.0.0.9', ['10.0.0.0/8'], '198.51.100.7'];
        yield 'malformed hop stops the chain' => ['10.0.0.5', '198.51.100.7, garbage', ['10.0.0.0/8'], '10.0.0.5'];
        yield 'trusted peer without header' => ['10.0.0.5', null, ['10.0.0.0/8'], '10.0.0.5'];
    }

    /**
     * @param list<string> $trusted
     */
    #[DataProvider('resolveProvider')]
    public function testResolve_VariousTopologies_ReturnsClientIp(string $remote, ?string $xff, array $trusted, string $expected): void
    {
        self::assertSame($expected, ClientIpResolver::resolve($remote, $xff, $trusted));
    }
}
