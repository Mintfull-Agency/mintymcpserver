<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\OAuthClient;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\OAuth\OAuthUrls;
use Mintfull\MintyMcpServer\OAuth\TokenService;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\OAuthClientRepository;
use Mintfull\MintyMcpServer\Repository\OAuthCodeRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class TokenServiceTest extends TestCase
{
    private TokenRepository&MockObject $tokens;

    private function service(): TokenService
    {
        $clients = $this->createMock(OAuthClientRepository::class);
        $clients->method('findByClientId')->willReturnCallback(static fn (string $id): ?OAuthClient => match ($id) {
            'public' => new OAuthClient(1, 'public', null, 'Claude Code', ['http://localhost:1/cb'], 'none', 1),
            'confidential' => new OAuthClient(2, 'confidential', hash('sha256', 's3cret'), 'Claude', ['https://claude.ai/api/mcp/auth_callback'], 'client_secret_basic', 1),
            default => null,
        });
        $settings = $this->createMock(ModuleSettings::class);
        $settings->method('isEnabled')->willReturn(true);
        $settings->method('isOAuthEnabled')->willReturn(true);
        $this->tokens = $this->createMock(TokenRepository::class);

        return new TokenService(
            $clients,
            $this->createMock(OAuthCodeRepository::class),
            $this->tokens,
            $settings,
            $this->createMock(AccessResolver::class),
            $this->createMock(EmployeePermissionChecker::class),
            $this->createMock(AuditLogRepository::class),
            $this->createMock(ModuleLogger::class)
        );
    }

    /**
     * @param array<string, string> $post
     */
    private function exchange(array $post, ?string $authorization = null): OAuthException
    {
        try {
            $this->service()->exchange($post, $authorization, '203.0.113.5', 1, new OAuthUrls('https://shop.fr/', true));
        } catch (OAuthException $e) {
            return $e;
        }
        self::fail('Expected an OAuth error');
    }

    private static function connection(int $rotatedSecondsAgo, int $idClient = 1): Token
    {
        $now = new \DateTimeImmutable();

        return new Token(9, 3, 1, 'Claude Code', 'OAuth', [Capability::PRODUCTS_READ], [], null, null, null, null, $now->modify('-1 day'), null, Token::SOURCE_OAUTH, $idClient, $now->modify(sprintf('+%d seconds', TokenService::ACCESS_TTL_SECONDS - $rotatedSecondsAgo)));
    }

    public function testExchange_UnknownClient_Returns401InvalidClient(): void
    {
        $e = $this->exchange(['grant_type' => 'refresh_token', 'client_id' => 'nope']);

        self::assertSame('invalid_client', $e->error);
        self::assertSame(401, $e->httpStatus);
    }

    public function testExchange_ConfidentialClientWrongBasicSecret_Returns401(): void
    {
        $e = $this->exchange(['grant_type' => 'refresh_token'], 'Basic ' . base64_encode('confidential:wrong'));

        self::assertSame('invalid_client', $e->error);
    }

    public function testExchange_ConfidentialClientWithoutSecret_Returns401(): void
    {
        self::assertSame('invalid_client', $this->exchange(['grant_type' => 'refresh_token', 'client_id' => 'confidential'])->error);
    }

    public function testExchange_UnsupportedGrant_ReturnsUnsupportedGrantType(): void
    {
        self::assertSame('unsupported_grant_type', $this->exchange(['grant_type' => 'password', 'client_id' => 'public'])->error);
    }

    public function testRefresh_ReplayLongAfterRotation_RevokesTheConnection(): void
    {
        $service = $this->service();
        $this->tokens->method('findByRefreshHash')->willReturn(null);
        $this->tokens->method('findByPreviousRefreshHash')->willReturn(self::connection(600));
        $this->tokens->expects(self::once())->method('revoke')->with(9, 0);

        $this->expectException(OAuthException::class);
        $service->exchange(['grant_type' => 'refresh_token', 'client_id' => 'public', 'refresh_token' => TokenService::generateRefreshToken()], null, '203.0.113.5', 1, new OAuthUrls('https://shop.fr/', true));
    }

    public function testRefresh_ParallelRefreshWithinGrace_DoesNotRevoke(): void
    {
        $service = $this->service();
        $this->tokens->method('findByRefreshHash')->willReturn(null);
        $this->tokens->method('findByPreviousRefreshHash')->willReturn(self::connection(5));
        $this->tokens->expects(self::never())->method('revoke');

        $this->expectException(OAuthException::class);
        $service->exchange(['grant_type' => 'refresh_token', 'client_id' => 'public', 'refresh_token' => TokenService::generateRefreshToken()], null, '203.0.113.5', 1, new OAuthUrls('https://shop.fr/', true));
    }

    public function testRefresh_TokenOfAnotherClient_IsRefusedWithoutRotation(): void
    {
        $service = $this->service();
        $this->tokens->method('findByRefreshHash')->willReturn(self::connection(600, 2));
        $this->tokens->expects(self::never())->method('rotateOAuthTokens');

        try {
            $service->exchange(['grant_type' => 'refresh_token', 'client_id' => 'public', 'refresh_token' => TokenService::generateRefreshToken()], null, '203.0.113.5', 1, new OAuthUrls('https://shop.fr/', true));
            self::fail('Expected an OAuth error');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->error);
        }
    }

    public function testNarrowedScopes_ResentScopeNamingARightOfAMissingModule_KeepsTheStoredScopes(): void
    {
        RightCatalog::useShared(null);

        // mymodule is not installed on this request: its right is unknown, the token only shows its other rights.
        self::assertNull(TokenService::narrowedScopes('products.read mymodule.reports.read orders.read', [Capability::PRODUCTS_READ, Capability::ORDERS_READ]));
    }

    /**
     * @return iterable<string, array{string, list<Capability>, list<string>}>
     */
    public static function narrowingProvider(): iterable
    {
        yield 'fewer rights' => ['products.read', [Capability::PRODUCTS_READ, Capability::ORDERS_READ], ['products.read']];
        yield 'fewer rights, unknown one named' => ['products.read mymodule.reports.read', [Capability::PRODUCTS_READ, Capability::ORDERS_READ], ['products.read']];
        yield 'same rights' => ['orders.read products.read', [Capability::PRODUCTS_READ, Capability::ORDERS_READ], ['orders.read', 'products.read']];
    }

    /**
     * @param list<Capability> $approved
     * @param list<string> $expected
     */
    #[DataProvider('narrowingProvider')]
    public function testNarrowedScopes_RequestWithKnownRights_ReturnsThem(string $scope, array $approved, array $expected): void
    {
        RightCatalog::useShared(null);

        self::assertSame($expected, RightCatalog::ids(TokenService::narrowedScopes($scope, $approved) ?? self::fail('Scopes expected')));
    }

    public function testNarrowedScopes_RightNotApproved_IsRefused(): void
    {
        RightCatalog::useShared(null);

        $this->expectException(OAuthException::class);
        TokenService::narrowedScopes('products.read products.delete', [Capability::PRODUCTS_READ]);
    }

    public function testAuthorizationCode_MalformedCode_ReturnsInvalidGrant(): void
    {
        self::assertSame('invalid_grant', $this->exchange(['grant_type' => 'authorization_code', 'client_id' => 'public', 'code' => 'abc'])->error);
    }
}
