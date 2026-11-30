<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\PublicAddressGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicAddressGuardTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testIsPublicIp_Address_ReturnsWhetherItIsPublic(string $ip, bool $expected): void
    {
        self::assertSame($expected, PublicAddressGuard::isPublicIp($ip));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function addresses(): array
    {
        return [
            'public v4' => ['51.38.1.1', true],
            'public v6' => ['2001:41d0::1', true],
            'loopback' => ['127.0.0.1', false],
            'private 10' => ['10.1.2.3', false],
            'private 192.168' => ['192.168.1.10', false],
            'cgnat' => ['100.64.0.1', false],
            'link-local metadata' => ['169.254.169.254', false],
            'mapped private' => ['::ffff:10.0.0.1', false],
            'v6 unique local' => ['fd00::1', false],
            'v6 ipv4-translated loopback' => ['::ffff:0:7f00:1', false],
            'v6 documentation 3fff' => ['3fff::1', false],
            'v6 outside global unicast' => ['5f00::1', false],
            'v6 nat64 of a public v4' => ['64:ff9b::808:808', true],
            'not an ip' => ['shop.example', false],
        ];
    }

    public function testAssertPublic_PrivateAddress_ThrowsWithTheCallerHint(): void
    {
        try {
            PublicAddressGuard::assertPublic('shop.example', ['51.38.1.1', '10.0.0.5'], 'my hint');
            self::fail('Expected a refusal');
        } catch (InvalidArgumentsException $e) {
            self::assertSame('"shop.example" is not a public address.', $e->getMessage());
            self::assertSame('my hint', $e->hint());
        }
    }

    public function testAssertPublic_Unresolved_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('cannot be resolved');

        PublicAddressGuard::assertPublic('nowhere.example', [], 'hint');
    }

    public function testResolve_IpLiteral_ResolvesToItself(): void
    {
        self::assertSame(['51.38.1.1'], PublicAddressGuard::resolve('51.38.1.1'));
    }

    /**
     * cURL reads these hosts as 127.0.0.1 (or decodes them to "localhost") and connects there
     * itself, ignoring the address pinned for the name: they must never be resolved.
     */
    #[DataProvider('hostsReadDifferentlyByCurl')]
    public function testResolve_HostCurlReadsDifferently_ResolvesToNothing(string $host): void
    {
        self::assertFalse(PublicAddressGuard::isPlainHostName($host));
        self::assertSame([], PublicAddressGuard::resolve($host));
    }

    #[DataProvider('plainHosts')]
    public function testIsPlainHostName_OrdinaryHost_IsAccepted(string $host): void
    {
        self::assertTrue(PublicAddressGuard::isPlainHostName($host));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function plainHosts(): array
    {
        return [
            'domain' => ['shop.example'],
            'upper case' => ['CDN.Shop.Example'],
            'digits and hyphens' => ['img-2.cdn123.example'],
            'underscore' => ['my_bucket.s3.example'],
            'trailing dot' => ['shop.example.'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hostsReadDifferentlyByCurl(): array
    {
        return [
            'decimal ipv4' => ['2130706433'],
            'short ipv4' => ['127.1'],
            'hex ipv4' => ['0x7f.0.0.1'],
            'octal ipv4' => ['0177.0.0.1'],
            'ipv4 with a trailing dot' => ['127.0.0.1.'],
            'percent-encoded name' => ['%6c%6fcalhost'],
            'internationalized name' => ["\u{24DB}ocalhost"],
            'bracketed ipv6' => ['[::1]'],
        ];
    }
}
