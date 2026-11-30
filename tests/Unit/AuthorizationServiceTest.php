<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\OAuthClient;
use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\OAuth\AuthorizationService;
use Mintfull\MintyMcpServer\OAuth\LoginSession;
use Mintfull\MintyMcpServer\OAuth\LoginThrottle;
use Mintfull\MintyMcpServer\OAuth\OAuthUrls;
use Mintfull\MintyMcpServer\OAuth\Pkce;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\EmployeeRepository;
use Mintfull\MintyMcpServer\Repository\OAuthClientRepository;
use Mintfull\MintyMcpServer\Repository\OAuthCodeRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthorizationServiceTest extends TestCase
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';
    private const LOOPBACK = 'http://127.0.0.1:33418/';
    private const VSCODE = 'https://vscode.dev/redirect';

    private function service(bool $oauthEnabled = true, bool $allowClaude = true): AuthorizationService
    {
        $clients = $this->createMock(OAuthClientRepository::class);
        $clients->method('findByClientId')->willReturnCallback(static fn (string $id): ?OAuthClient => match ($id) {
            'known' => new OAuthClient(1, 'known', null, 'Claude', [self::REDIRECT], 'none', 1),
            // Registered while vscode.dev was an allowed host; the administrator has removed it since.
            'mixed' => new OAuthClient(2, 'mixed', null, 'VS Code', [self::LOOPBACK, self::VSCODE], 'none', 1),
            default => null,
        });
        $settings = $this->createMock(ModuleSettings::class);
        $settings->method('isEnabled')->willReturn(true);
        $settings->method('isOAuthEnabled')->willReturn($oauthEnabled);
        $settings->method('oauthAllowsClaude')->willReturn($allowClaude);
        $settings->method('oauthAllowsLocalApps')->willReturn(true);
        $settings->method('oauthExtraRedirectHosts')->willReturn([]);

        return new AuthorizationService(
            $clients,
            $this->createMock(OAuthCodeRepository::class),
            $settings,
            $this->createMock(AccessResolver::class),
            $this->createMock(EmployeePermissionChecker::class),
            $this->createMock(LoginThrottle::class),
            $this->createMock(AuditLogRepository::class),
            $this->createMock(EmployeeRepository::class)
        );
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private static function query(array $overrides = []): array
    {
        return $overrides + [
            'response_type' => 'code',
            'client_id' => 'known',
            'redirect_uri' => self::REDIRECT,
            'state' => 'abc',
            'code_challenge' => Pkce::challengeFor(str_repeat('v', 50)),
            'code_challenge_method' => 'S256',
            'scope' => 'products.read stats.read unknown.scope',
            'resource' => 'https://shop.fr/module/mintymcpserver/mcp',
        ];
    }

    public function testParse_ValidRequest_KeepsKnownScopes(): void
    {
        $request = $this->service()->parse(self::query(), 1, new OAuthUrls('https://shop.fr/', true));

        self::assertSame(self::REDIRECT, $request->redirectUri);
        self::assertSame(['products.read', 'stats.read'], Capability::toValues($request->requestedScopes ?? []));
    }

    public function testParse_SameRequestOnAnotherShop_GetsAnotherLoginFingerprint(): void
    {
        $urls = new OAuthUrls('https://shop.fr/', true);
        $onShop1 = $this->service()->parse(self::query(), 1, $urls);

        self::assertSame(1, $onShop1->idShop);
        self::assertSame($onShop1->fingerprint(), $this->service()->parse(self::query(), 1, $urls)->fingerprint());
        // A login cookie made on shop 1 (maybe without its e-mail code) must lead back to the login on shop 2.
        self::assertNotSame($onShop1->fingerprint(), $this->service()->parse(self::query(), 2, $urls)->fingerprint());
    }

    public function testLoginSession_CookieFromAnotherShop_IsNotLoggedIn(): void
    {
        $urls = new OAuthUrls('https://shop.fr/', true);
        $onShop1 = $this->service()->parse(self::query(), 1, $urls)->fingerprint();
        $onShop2 = $this->service()->parse(self::query(), 2, $urls)->fingerprint();
        $loggedIn = new LoginSession(str_repeat('k', 32), null, 1000);
        $loggedIn->logIn(7, $onShop1);
        $pending = new LoginSession(str_repeat('k', 32), null, 1000);
        $pending->startVerification(7, $onShop1, 'challenge');

        $copiedLogin = new LoginSession(str_repeat('k', 32), $loggedIn->cookieValue(), 1001);
        $copiedPending = new LoginSession(str_repeat('k', 32), $pending->cookieValue(), 1001);

        self::assertSame(7, $copiedLogin->employeeFor($onShop1));
        self::assertNull($copiedLogin->employeeFor($onShop2));
        self::assertNull($copiedPending->pendingVerification($onShop2));
    }

    /**
     * @return iterable<string, array{array<string, string>, string, bool, bool}>
     */
    public static function failureProvider(): iterable
    {
        yield 'unknown client' => [['client_id' => 'nope'], 'invalid_client', false, true];
        yield 'unregistered redirect' => [['redirect_uri' => 'https://claude.ai/other'], 'invalid_request', false, true];
        yield 'claude not allowed' => [[], 'access_denied', false, false];
        // Refused before the login page: the token endpoint would refuse this client after the employee approved.
        yield 'another registered URI no longer allowed' => [
            ['client_id' => 'mixed', 'redirect_uri' => self::LOOPBACK],
            'access_denied',
            false,
            true,
        ];
        yield 'missing PKCE' => [['code_challenge' => ''], 'invalid_request', true, true];
        yield 'plain PKCE' => [['code_challenge_method' => 'plain'], 'invalid_request', true, true];
        yield 'token flow' => [['response_type' => 'token'], 'unsupported_response_type', true, true];
        yield 'foreign resource' => [['resource' => 'https://other.fr/mcp'], 'invalid_target', true, true];
    }

    /**
     * @param array<string, string> $overrides
     */
    #[DataProvider('failureProvider')]
    public function testParse_InvalidRequest_RedirectsOnlyWhenTheRedirectUriIsTrusted(array $overrides, string $error, bool $redirected, bool $allowClaude): void
    {
        try {
            $this->service(true, $allowClaude)->parse(self::query($overrides), 1, new OAuthUrls('https://shop.fr/', true));
            self::fail('Expected an OAuth error');
        } catch (OAuthException $e) {
            self::assertSame($error, $e->error);
            self::assertSame($redirected, null !== $e->redirectUrl);
            if ($redirected) {
                self::assertStringStartsWith(self::REDIRECT . '?error=' . $error, (string) $e->redirectUrl);
                self::assertStringContainsString('state=abc', (string) $e->redirectUrl);
                self::assertStringContainsString('iss=' . rawurlencode('https://shop.fr/module/mintymcpserver'), (string) $e->redirectUrl);
            }
        }
    }

    public function testParse_OAuthSwitchedOff_ShowsThePageWithoutRedirecting(): void
    {
        try {
            $this->service(false)->parse(self::query(), 1, new OAuthUrls('https://shop.fr/', true));
            self::fail('Expected an OAuth error');
        } catch (OAuthException $e) {
            self::assertSame(AuthorizationService::ERROR_SWITCHED_OFF, $e->error);
            self::assertNull($e->redirectUrl);
        }
    }
}
