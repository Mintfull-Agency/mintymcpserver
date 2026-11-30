<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\OAuth\OAuthMetadata;
use Mintfull\MintyMcpServer\OAuth\OAuthUrls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OAuthUrlsTest extends TestCase
{
    public function testEndpoints_FriendlyUrls_LiveUnderTheIssuer(): void
    {
        $urls = new OAuthUrls('https://www.shop.fr/', true);

        self::assertSame('https://www.shop.fr/module/mintymcpserver/mcp', $urls->resource());
        self::assertSame('https://www.shop.fr/module/mintymcpserver', $urls->issuer());
        self::assertSame('https://www.shop.fr/module/mintymcpserver/authorize', $urls->authorizationEndpoint());
        self::assertSame('https://www.shop.fr/module/mintymcpserver/.well-known/oauth-protected-resource', $urls->resourceMetadata());
    }

    public function testEndpoints_ShopInSubdirectory_KeepTheSubdirectory(): void
    {
        $urls = new OAuthUrls('https://host.fr/boutique/', true);

        self::assertSame('https://host.fr/boutique/module/mintymcpserver/token', $urls->tokenEndpoint());
    }

    public function testEndpoints_NoFriendlyUrls_UseTheLegacyLink(): void
    {
        $urls = new OAuthUrls('https://www.shop.fr/', false, static fn (string $controller, array $params): string => 'legacy:' . $controller . ':' . http_build_query($params));

        self::assertSame('legacy:mcp:', $urls->resource());
        self::assertSame('legacy:wellknown:document=resource', $urls->resourceMetadata());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function resourceProvider(): iterable
    {
        yield 'canonical' => ['https://www.shop.fr/module/mintymcpserver/mcp', true];
        yield 'trailing slash' => ['https://www.shop.fr/module/mintymcpserver/mcp/', true];
        yield 'language prefix' => ['https://www.shop.fr/fr/module/mintymcpserver/mcp', true];
        yield 'regional language prefix' => ['https://www.shop.fr/fr-be/module/mintymcpserver/mcp', true];
        yield 'other shop' => ['https://other.fr/module/mintymcpserver/mcp', false];
        yield 'other module' => ['https://www.shop.fr/module/ps_mcp_server/mcp', false];
        yield 'root MCP server' => ['https://www.shop.fr/mcp', false];
    }

    #[DataProvider('resourceProvider')]
    public function testIsThisResource_Variants_ReturnsExpected(string $resource, bool $expected): void
    {
        self::assertSame($expected, (new OAuthUrls('https://www.shop.fr/', true))->isThisResource($resource));
    }

    public function testMetadata_Documents_PointToEachOther(): void
    {
        $urls = new OAuthUrls('https://www.shop.fr/', true);
        $resource = OAuthMetadata::protectedResource($urls, 'Shop');
        $server = OAuthMetadata::authorizationServer($urls);

        self::assertSame($urls->resource(), $resource['resource']);
        self::assertSame([$server['issuer']], $resource['authorization_servers']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertContains('refresh_token', $server['grant_types_supported']);
        self::assertTrue($server['authorization_response_iss_parameter_supported']);
    }
}
