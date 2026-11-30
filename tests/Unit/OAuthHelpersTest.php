<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Exception\AuthenticationException;
use Mintfull\MintyMcpServer\Http\McpHttpHandler;
use Mintfull\MintyMcpServer\OAuth\AuthorizationService;
use Mintfull\MintyMcpServer\OAuth\ClientRegistrar;
use Mintfull\MintyMcpServer\OAuth\LoginThrottle;
use Mintfull\MintyMcpServer\OAuth\TokenService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OAuthHelpersTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function nameProvider(): iterable
    {
        yield 'plain' => ['Claude', 'Claude'];
        yield 'markup removed' => ['<script>alert(1)</script>Claude', 'scriptalert(1)/scriptClaude'];
        yield 'braces and equals removed' => ['{{a=b}}', 'ab'];
        yield 'control characters removed' => ["Cla\u{0000}ude\u{202E}", 'Claude'];
        yield 'whitespace collapsed' => ["  Claude \n Code  ", 'Claude Code'];
        yield 'truncated' => [str_repeat('é', 80), str_repeat('é', 64)];
    }

    #[DataProvider('nameProvider')]
    public function testCleanName_UntrustedClientName_IsSafeToDisplay(string $raw, string $expected): void
    {
        self::assertSame($expected, ClientRegistrar::cleanName($raw));
    }

    public function testRedirectWith_ExistingQuery_AppendsAndSkipsNull(): void
    {
        self::assertSame(
            'https://claude.ai/cb?a=1&code=c%20d&iss=https%3A%2F%2Fshop',
            AuthorizationService::redirectWith('https://claude.ai/cb?a=1', ['code' => 'c d', 'state' => null, 'iss' => 'https://shop'])
        );
    }

    public function testWwwAuthenticate_NoCredentials_HasNoErrorButPointsToMetadata(): void
    {
        $header = McpHttpHandler::wwwAuthenticate(new AuthenticationException('No token', 401, null, null, null, true), 'https://shop/module/mintymcpserver/.well-known/oauth-protected-resource');

        self::assertStringNotContainsString('error=', $header);
        self::assertStringContainsString('resource_metadata="https://shop/module/mintymcpserver/.well-known/oauth-protected-resource"', $header);
    }

    public function testWwwAuthenticate_InvalidToken_HasErrorCode(): void
    {
        $header = McpHttpHandler::wwwAuthenticate(new AuthenticationException('Bad "token"'), null);

        self::assertStringContainsString('error="invalid_token"', $header);
        self::assertStringContainsString('error_description="Bad \"token\""', $header);
    }

    public function testRefreshToken_Format_IsRecognised(): void
    {
        $token = TokenService::generateRefreshToken();

        self::assertTrue(TokenService::looksLikeRefreshToken($token));
        self::assertFalse(TokenService::looksLikeRefreshToken('mcp_' . substr($token, 5)));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function sharedAddressProvider(): iterable
    {
        yield 'kubernetes pod' => ['10.42.3.7', true];
        yield 'docker bridge' => ['172.18.0.1', true];
        yield 'loopback' => ['127.0.0.1', true];
        yield 'public ipv4' => ['203.0.113.5', false];
        yield 'public ipv6' => ['2001:db8::1', false];
    }

    #[DataProvider('sharedAddressProvider')]
    public function testIsSharedAddress_ProxyAddresses_AreNotThrottledPerIp(string $ip, bool $shared): void
    {
        self::assertSame($shared, LoginThrottle::isSharedAddress($ip));
    }

    public function testAccountKey_KnownEmployee_SharesOneBudgetWhateverTheSpelling(): void
    {
        self::assertSame(LoginThrottle::accountKey('Jane@Shop.fr', 4), LoginThrottle::accountKey('jane@shöp.fr', 4));
    }

    public function testAccountKey_UnknownEmail_FoldsCaseAndAccents(): void
    {
        self::assertSame(LoginThrottle::accountKey('Nobody@Shop.fr', null), LoginThrottle::accountKey('nobody@shöp.fr ', null));
        self::assertNotSame(LoginThrottle::accountKey('nobody@shop.fr', null), LoginThrottle::accountKey('other@shop.fr', null));
    }
}
