<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\OAuth\RedirectUriPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedirectUriPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function defaultPolicyProvider(): iterable
    {
        yield 'claude.ai callback' => ['https://claude.ai/api/mcp/auth_callback', true];
        yield 'claude.com callback' => ['https://claude.com/api/mcp/auth_callback', true];
        yield 'Claude Code loopback' => ['http://localhost:51234/callback', true];
        yield 'loopback ipv4' => ['http://127.0.0.1:8080/cb', true];
        yield 'loopback ipv6' => ['http://[::1]:8080/cb', true];
        yield 'other path on claude.ai' => ['https://claude.ai/chat/abc', false];
        yield 'callback with query' => ['https://claude.ai/api/mcp/auth_callback?x=1', false];
        yield 'callback on another port' => ['https://claude.ai:8443/api/mcp/auth_callback', false];
        yield 'look-alike domain' => ['https://claude.ai.evil.example/cb', false];
        yield 'subdomain of claude.ai' => ['https://evil.claude.ai/cb', false];
        yield 'plain http elsewhere' => ['http://claude.ai/cb', false];
        yield 'unknown https host' => ['https://evil.example/cb', false];
        yield 'fragment' => ['https://claude.ai/cb#x', false];
        yield 'credentials in URL' => ['https://user:pass@claude.ai/cb', false];
        yield 'custom scheme' => ['cursor://callback', false];
        yield 'javascript scheme' => ['javascript:alert(1)', false];
        yield 'relative' => ['/callback', false];
        yield 'whitespace' => ['https://claude.ai/cb x', false];
        yield 'ChatGPT callback, not allowed by default' => ['https://chatgpt.com/connector_platform_oauth_redirect', false];
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function chatGptProvider(): iterable
    {
        yield 'stable callback' => ['https://chatgpt.com/connector_platform_oauth_redirect', true];
        yield 'callback per connection' => ['https://chatgpt.com/connector/oauth/abc_DEF-123', true];
        yield 'other path on chatgpt.com' => ['https://chatgpt.com/c/abc', false];
        yield 'callback id with a slash' => ['https://chatgpt.com/connector/oauth/abc/def', false];
        yield 'empty callback id' => ['https://chatgpt.com/connector/oauth/', false];
        yield 'callback with query' => ['https://chatgpt.com/connector_platform_oauth_redirect?x=1', false];
        yield 'callback on another port' => ['https://chatgpt.com:8443/connector_platform_oauth_redirect', false];
        yield 'plain http' => ['http://chatgpt.com/connector_platform_oauth_redirect', false];
        yield 'subdomain of chatgpt.com' => ['https://evil.chatgpt.com/connector_platform_oauth_redirect', false];
        yield 'look-alike domain' => ['https://chatgpt.com.evil.example/connector_platform_oauth_redirect', false];
        yield 'legacy chat.openai.com' => ['https://chat.openai.com/connector_platform_oauth_redirect', false];
    }

    #[DataProvider('chatGptProvider')]
    public function testRejectionReason_ChatGptAllowed_AcceptsOnlyItsCallbacks(string $uri, bool $accepted): void
    {
        $policy = new RedirectUriPolicy(false, false, [], true);

        self::assertSame($accepted, null === $policy->rejectionReason($uri));
    }

    public function testRejectionReason_ChatGptNotAllowed_SaysHowToAllowIt(): void
    {
        $policy = new RedirectUriPolicy(true, true, []);

        self::assertStringContainsString('ChatGPT (chatgpt.com) is not allowed', (string) $policy->rejectionReason('https://chatgpt.com/connector_platform_oauth_redirect'));
    }

    #[DataProvider('defaultPolicyProvider')]
    public function testRejectionReason_DefaultPolicy_AcceptsOnlyClaudeAndLoopback(string $uri, bool $accepted): void
    {
        $policy = new RedirectUriPolicy(true, true, []);

        self::assertSame($accepted, null === $policy->rejectionReason($uri));
    }

    public function testRejectionReason_ClaudeDisabled_RefusesClaude(): void
    {
        $policy = new RedirectUriPolicy(false, true, []);

        self::assertNotNull($policy->rejectionReason('https://claude.ai/api/mcp/auth_callback'));
        self::assertNull($policy->rejectionReason('http://localhost:1234/callback'));
    }

    public function testRejectionReason_LocalDisabled_RefusesLoopback(): void
    {
        $policy = new RedirectUriPolicy(true, false, []);

        self::assertNotNull($policy->rejectionReason('http://localhost:1234/callback'));
    }

    public function testRejectionReason_ChatGptTypedAsExtraHost_FollowsTheChatGptBoxOnly(): void
    {
        $policy = new RedirectUriPolicy(false, false, ['chatgpt.com']);

        self::assertNotNull($policy->rejectionReason('https://chatgpt.com/connector_platform_oauth_redirect'));
        self::assertNotNull($policy->rejectionReason('https://chatgpt.com/c/abc'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function namedHostProvider(): iterable
    {
        yield 'claude.ai' => ['claude.ai', true];
        yield 'claude.com' => ['claude.com', true];
        yield 'chatgpt.com' => ['chatgpt.com', true];
        yield 'upper case' => ['ChatGPT.com', true];
        yield 'subdomain' => ['app.chatgpt.com', false];
        yield 'other application' => ['app.example.com', false];
    }

    #[DataProvider('namedHostProvider')]
    public function testIsNamedApplicationHost_Host_TellsWhetherItHasItsOwnBox(string $host, bool $named): void
    {
        self::assertSame($named, RedirectUriPolicy::isNamedApplicationHost($host));
    }

    public function testRejectionReason_ExtraHost_AcceptedOverHttpsOnly(): void
    {
        $policy = new RedirectUriPolicy(false, false, ['app.example.com']);

        self::assertNull($policy->rejectionReason('https://app.example.com/oauth/callback'));
        self::assertNotNull($policy->rejectionReason('http://app.example.com/oauth/callback'));
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function clientProvider(): iterable
    {
        $loopback = 'http://127.0.0.1:33418/';

        yield 'every URI allowed' => [[$loopback, 'https://claude.ai/api/mcp/auth_callback'], true];
        yield 'one URI no longer allowed' => [[$loopback, 'https://vscode.dev/redirect'], false];
        yield 'no URI (damaged record)' => [[], false];
    }

    /**
     * @param list<string> $redirectUris
     */
    #[DataProvider('clientProvider')]
    public function testClientRejectionReason_RegisteredUris_AllMustBeAllowed(array $redirectUris, bool $accepted): void
    {
        $policy = new RedirectUriPolicy(true, true, []);

        self::assertSame($accepted, null === $policy->clientRejectionReason($redirectUris));
    }

    /**
     * @return iterable<string, array{string, list<string>, bool}>
     */
    public static function matchProvider(): iterable
    {
        $claude = ['https://claude.ai/api/mcp/auth_callback'];
        $local = ['http://localhost:33418/callback'];

        yield 'exact' => ['https://claude.ai/api/mcp/auth_callback', $claude, true];
        yield 'other path' => ['https://claude.ai/api/other', $claude, false];
        yield 'extra query' => ['https://claude.ai/api/mcp/auth_callback?x=1', $claude, false];
        yield 'loopback other port' => ['http://localhost:50000/callback', $local, true];
        yield 'loopback other path' => ['http://localhost:50000/other', $local, false];
        yield 'loopback other host' => ['http://127.0.0.1:33418/callback', $local, false];
        yield 'https host with other port' => ['https://claude.ai:8443/api/mcp/auth_callback', $claude, false];
    }

    /**
     * @param list<string> $registered
     */
    #[DataProvider('matchProvider')]
    public function testMatches_RequestedUri_ComparesAsRfc8252(string $requested, array $registered, bool $expected): void
    {
        self::assertSame($expected, RedirectUriPolicy::matches($requested, $registered));
    }
}
