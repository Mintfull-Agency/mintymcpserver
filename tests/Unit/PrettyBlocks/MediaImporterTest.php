<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\PrettyBlocks\MediaImporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MediaImporterTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function provideUnsafeAddresses(): iterable
    {
        yield 'loopback' => [['127.0.0.1']];
        yield 'private' => [['10.2.3.4']];
        yield 'link local' => [['169.254.169.254']];
        yield 'one private among public' => [['51.38.1.1', '192.168.1.10']];
        yield 'ipv6 loopback' => [['::1']];
        yield 'unresolved' => [[]];
        yield 'ipv4-mapped loopback' => [['::ffff:127.0.0.1']];
        yield 'ipv4-mapped private, hex form' => [['::ffff:a00:1']];
        yield 'ipv4-compatible loopback' => [['::127.0.0.1']];
        yield 'nat64 of a private address' => [['64:ff9b::a00:1']];
        yield '6to4 of the loopback' => [['2002:7f00:1::']];
        yield 'teredo' => [['2001:0:4136:e378:8000:63bf:3fff:fdd2']];
        yield 'ipv6 unique local' => [['fd00::1']];
        yield 'ipv6 site local' => [['fec0::1']];
        yield 'ipv6 multicast' => [['ff02::1']];
        yield 'shared address space (CGNAT)' => [['100.64.0.1']];
        yield 'benchmarking' => [['198.18.0.1']];
        yield 'multicast' => [['224.0.0.1']];
        yield 'unspecified' => [['0.0.0.0']];
        yield 'not an address' => [['example.test']];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providePublicAddresses(): iterable
    {
        yield 'ipv4' => ['51.38.1.1'];
        yield 'ipv6' => ['2001:41d0::1'];
        yield 'ipv4-mapped public' => ['::ffff:8.8.8.8'];
        yield 'nat64 of a public address' => ['64:ff9b::808:808'];
        yield '6to4 of a public address' => ['2002:808:808::1'];
    }

    #[DataProvider('providePublicAddresses')]
    public function testIsPublicIp_PublicAddress_ReturnsTrue(string $ip): void
    {
        self::assertTrue(MediaImporter::isPublicIp($ip));
    }

    /**
     * @param list<string> $ips
     */
    #[DataProvider('provideUnsafeAddresses')]
    public function testAssertPublic_UnsafeAddress_Throws(array $ips): void
    {
        $this->expectException(InvalidArgumentsException::class);

        MediaImporter::assertPublic('example.test', $ips);
    }

    public function testAssertPublic_PublicAddress_Passes(): void
    {
        MediaImporter::assertPublic('example.test', ['51.38.1.1', '2001:41d0::1']);

        $this->addToAssertionCount(1);
    }

    public function testDirectory_UploadPath_ResolvesUnderTheRoot(): void
    {
        $root = sys_get_temp_dir() . '/mintymcp-' . uniqid();
        mkdir($root . '/img/modules/x', 0777, true);

        self::assertSame($root . '/img/modules/x/', MediaImporter::directory('$/img/modules/x/', $root));
    }

    public function testDirectory_PathLeavingTheShop_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        MediaImporter::directory('$/img/../../etc/', sys_get_temp_dir());
    }
}
