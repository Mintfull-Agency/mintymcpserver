<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\OAuthClient;
use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\OAuth\ClientRegistrar;
use Mintfull\MintyMcpServer\OAuth\LoginThrottle;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\OAuthClientRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientRegistrarTest extends TestCase
{
    /** @var list<array{secretHash: ?string, authMethod: string}> */
    private array $created = [];

    private function registrar(bool $enabled = true, bool $throttled = false): ClientRegistrar
    {
        $clients = $this->createMock(OAuthClientRepository::class);
        $clients->method('create')->willReturnCallback(function (string $clientId, ?string $secretHash, string $name, array $uris, string $authMethod, int $idShop): OAuthClient {
            $this->created[] = ['secretHash' => $secretHash, 'authMethod' => $authMethod];

            return new OAuthClient(1, $clientId, $secretHash, $name, $uris, $authMethod, $idShop);
        });
        $settings = $this->createMock(ModuleSettings::class);
        $settings->method('isEnabled')->willReturn(true);
        $settings->method('isOAuthEnabled')->willReturn($enabled);
        $settings->method('oauthAllowsClaude')->willReturn(true);
        $settings->method('oauthAllowsLocalApps')->willReturn(true);
        $settings->method('oauthExtraRedirectHosts')->willReturn([]);
        $throttle = $this->createMock(LoginThrottle::class);
        $throttle->method('isRegistrationBlocked')->willReturn($throttled);

        return new ClientRegistrar($clients, $settings, $throttle, $this->createMock(AuditLogRepository::class));
    }

    public function testRegister_PublicClaudeCodeClient_ReturnsClientWithoutSecret(): void
    {
        $response = $this->registrar()->register([
            'client_name' => 'Claude Code',
            'redirect_uris' => ['http://localhost:4242/callback'],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ], 1, '203.0.113.5');

        self::assertStringStartsWith('mcp-client-', $response['client_id']);
        self::assertArrayNotHasKey('client_secret', $response);
        self::assertNull($this->created[0]['secretHash']);
    }

    public function testRegister_NoAuthMethod_DefaultsToClientSecretBasicAndStoresOnlyTheHash(): void
    {
        $response = $this->registrar()->register(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']], 1, '203.0.113.5');

        self::assertSame('client_secret_basic', $response['token_endpoint_auth_method']);
        self::assertSame(hash('sha256', $response['client_secret']), $this->created[0]['secretHash']);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'not an object' => [['https://claude.ai/api/mcp/auth_callback'], 'invalid_client_metadata'];
        yield 'no redirect uri' => [['client_name' => 'x'], 'invalid_redirect_uri'];
        yield 'foreign redirect host' => [['redirect_uris' => ['https://evil.example/cb']], 'invalid_redirect_uri'];
        yield 'redirect uri not a string' => [['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', ['nested']]], 'invalid_redirect_uri'];
        yield 'one of two redirect uris not allowed' => [['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback', 'https://evil.example/cb']], 'invalid_redirect_uri'];
        yield 'nested grant types' => [['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'grant_types' => [['authorization_code']]], 'invalid_client_metadata'];
        yield 'implicit grant' => [['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'grant_types' => ['implicit']], 'invalid_client_metadata'];
        yield 'token response type' => [['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'response_types' => ['token']], 'invalid_client_metadata'];
        yield 'unknown auth method' => [['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'private_key_jwt'], 'invalid_client_metadata'];
    }

    #[DataProvider('invalidProvider')]
    public function testRegister_InvalidMetadata_ThrowsOAuthError(mixed $metadata, string $error): void
    {
        try {
            $this->registrar()->register($metadata, 1, '203.0.113.5');
            self::fail('Expected an OAuth error');
        } catch (OAuthException $e) {
            self::assertSame($error, $e->error);
            self::assertSame([], $this->created);
        }
    }

    public function testRegister_OAuthSwitchedOff_Returns403(): void
    {
        try {
            $this->registrar(false)->register(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']], 1, '203.0.113.5');
            self::fail('Expected an OAuth error');
        } catch (OAuthException $e) {
            self::assertSame('access_denied', $e->error);
            self::assertSame(403, $e->httpStatus);
        }
    }

    public function testRegister_Throttled_Returns429(): void
    {
        try {
            $this->registrar(true, true)->register(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']], 1, '203.0.113.5');
            self::fail('Expected an OAuth error');
        } catch (OAuthException $e) {
            self::assertSame(429, $e->httpStatus);
        }
    }
}
