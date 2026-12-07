<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Admin\TabPath;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\AuthorizationRequest;
use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\EmployeeRepository;
use Mintfull\MintyMcpServer\Repository\OAuthClientRepository;
use Mintfull\MintyMcpServer\Repository\OAuthCodeRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * Authorization endpoint logic: validate the request, log the employee in with their back-office
 * account, and turn their approval into a single-use authorization code.
 */
class AuthorizationService
{
    public const CODE_PREFIX = 'mcpc_';
    /** Shown on the page only (never sent to the client): connecting is switched off on the shop. */
    public const ERROR_SWITCHED_OFF = 'switched_off';
    private const CODE_TTL_SECONDS = 300;
    private const MAX_STATE_LENGTH = 2048;

    public function __construct(
        private readonly OAuthClientRepository $clients,
        private readonly OAuthCodeRepository $codes,
        private readonly ModuleSettings $settings,
        private readonly AccessResolver $accessResolver,
        private readonly EmployeePermissionChecker $permissionChecker,
        private readonly LoginThrottle $throttle,
        private readonly AuditLogRepository $auditLog,
        private readonly EmployeeRepository $employees,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @throws OAuthException with a redirect URL when the error can go back to the client
     */
    public function parse(array $query, int $idShop, OAuthUrls $urls): AuthorizationRequest
    {
        $clientId = self::string($query, 'client_id');
        $client = null === $clientId ? null : $this->clients->findByClientId($clientId);
        if (null === $client) {
            throw new OAuthException('invalid_client', 'This application is unknown on this shop. In your AI assistant, remove the connector and add it again.');
        }

        $redirectUri = self::string($query, 'redirect_uri');
        if (null === $redirectUri && 1 === count($client->redirectUris)) {
            $redirectUri = $client->redirectUris[0];
        }
        if (null === $redirectUri || !RedirectUriPolicy::matches($redirectUri, $client->redirectUris)) {
            throw new OAuthException('invalid_request', 'The return address sent by the application was not registered. In your AI assistant, remove the connector and add it again.');
        }
        // Every registered URI, not only the requested one: the token endpoint refuses a client as a whole,
        // so a client with one URI no longer allowed must not get through the login page first.
        $policy = RedirectUriPolicy::fromSettings($this->settings);
        $reason = $policy->rejectionReason($redirectUri) ?? $policy->clientRejectionReason($client->redirectUris);
        if (null !== $reason) {
            throw new OAuthException('access_denied', $reason);
        }

        if (!$this->settings->isEnabled($idShop) || !$this->settings->isOAuthEnabled($idShop)) {
            throw new OAuthException(self::ERROR_SWITCHED_OFF, 'Connecting an MCP client with a back-office account is switched off on this shop. A super administrator can switch it on in ' . TabPath::SETTINGS . '.');
        }

        // From here on the redirect URI is trusted: errors go back to the application.
        $state = self::string($query, 'state');
        $fail = fn (string $error, string $description): OAuthException => OAuthException::redirectable($error, $description)
            ->withRedirectUrl(self::redirectWith($redirectUri, [
                'error' => $error,
                'error_description' => $description,
                'state' => null === $state ? null : mb_substr($state, 0, self::MAX_STATE_LENGTH),
                'iss' => $urls->issuer(),
            ]));

        if (null !== $state && strlen($state) > self::MAX_STATE_LENGTH) {
            throw $fail('invalid_request', 'The state parameter is too long.');
        }
        if ('code' !== self::string($query, 'response_type')) {
            throw $fail('unsupported_response_type', 'Only response_type=code is supported.');
        }
        $challenge = self::string($query, 'code_challenge');
        if (null === $challenge || Pkce::METHOD !== self::string($query, 'code_challenge_method')) {
            throw $fail('invalid_request', 'PKCE is required: send code_challenge with code_challenge_method=S256.');
        }
        if (!Pkce::isValidChallenge($challenge)) {
            throw $fail('invalid_request', 'code_challenge is not a valid S256 challenge.');
        }
        $resource = self::string($query, 'resource');
        if (null !== $resource && !$urls->isThisResource($resource)) {
            throw $fail('invalid_target', 'The resource parameter does not designate the MCP server of this shop.');
        }

        $scope = self::string($query, 'scope');
        $requested = null === $scope ? null : RightCatalog::resolve(preg_split('/\s+/', trim($scope)) ?: []);

        return new AuthorizationRequest($client, $redirectUri, $state, $challenge, $resource, [] === $requested ? null : $requested, $idShop);
    }

    /**
     * Checks the back-office credentials. Throws a message meant for the person in front of the page.
     *
     * @param bool $codeFollows an e-mail code is asked next (see EmailCodeVerifier): the employee is not logged in yet
     *
     * @throws LoginFailedException
     */
    public function login(string $email, #[\SensitiveParameter] string $password, string $ip, int $idShop, bool $codeFollows = false): \Employee
    {
        $email = trim($email);
        $accountKey = LoginThrottle::accountKey($email, $this->employees->idByEmail($email));

        if ($this->throttle->isLoginBlocked($accountKey, $ip)) {
            $this->auditLogin($idShop, $ip, null, AuditEntry::STATUS_RATE_LIMITED, 'Login blocked after repeated failures', $accountKey);

            throw new LoginFailedException('Too many failed attempts. Wait %minutes% minutes, then try again.', ['%minutes%' => LoginThrottle::lockMinutes()]);
        }

        $employee = new \Employee();
        $found = '' !== $password && \Validate::isEmail($email) && false !== $employee->getByEmail($email, $password);
        if (!$found || !\Validate::isLoadedObject($employee)) {
            $this->auditLogin($idShop, $ip, null, AuditEntry::STATUS_DENIED, 'Wrong email or password', $accountKey);

            throw new LoginFailedException('Wrong email or password. Use the email and password of your back-office account.');
        }

        if (!$this->permissionChecker->canUseMcp($employee)) {
            $this->auditLogin($idShop, $ip, (int) $employee->id, AuditEntry::STATUS_DENIED, 'Profile not allowed to use MCP', $accountKey);

            throw new LoginFailedException('Your profile is not allowed to use an AI assistant on this shop. Ask a super administrator to tick it in Advanced Parameters > MCP server > Settings.');
        }
        if (!$this->permissionChecker->canAccessShop($employee, $idShop)) {
            $this->auditLogin($idShop, $ip, (int) $employee->id, AuditEntry::STATUS_DENIED, 'No access to this shop', $accountKey);

            throw new LoginFailedException('Your account has no access to this shop.');
        }

        $this->auditLogin($idShop, $ip, (int) $employee->id, AuditEntry::STATUS_OK, $codeFollows ? 'Password accepted, e-mail code to check' : 'Logged in', null);

        return $employee;
    }

    /**
     * @return list<RightInterface>
     */
    public function grantable(\Employee $employee, int $idShop): array
    {
        return $this->accessResolver->grantableCapabilities($employee, $idShop);
    }

    /**
     * Records the approval and returns the URL that sends the employee back to the application.
     *
     * @param list<RightInterface> $scopes
     */
    public function approve(AuthorizationRequest $request, \Employee $employee, int $idShop, array $scopes, OAuthUrls $urls, string $ip): string
    {
        $scopes = RightCatalog::intersect($scopes, $this->grantable($employee, $idShop));
        if ([] === $scopes) {
            throw new OAuthException('invalid_scope', 'Choose at least one right.');
        }

        $code = self::CODE_PREFIX . bin2hex(random_bytes(32));
        $this->codes->create(
            hash('sha256', $code),
            $request->client->id,
            (int) $employee->id,
            $idShop,
            $scopes,
            $request->redirectUri,
            $request->codeChallenge,
            $request->resource,
            (new \DateTimeImmutable())->modify(sprintf('+%d seconds', self::CODE_TTL_SECONDS))
        );

        $this->auditLog->add(new AuditEntry(
            null,
            (int) $employee->id,
            $idShop,
            'oauth.authorize',
            AuditEntry::STATUS_OK,
            sprintf('Approved %s (%s): %s', $request->client->name, RedirectUriPolicy::displayHost($request->redirectUri), implode(', ', RightCatalog::ids($scopes))),
            null,
            0,
            $ip
        ));

        if (1 === random_int(1, 20)) {
            $this->codes->purgeExpired();
        }

        return self::redirectWith($request->redirectUri, ['code' => $code, 'state' => $request->state, 'iss' => $urls->issuer()]);
    }

    public function deny(AuthorizationRequest $request, ?int $idEmployee, int $idShop, OAuthUrls $urls, string $ip): string
    {
        $this->auditLog->add(new AuditEntry(
            null,
            $idEmployee,
            $idShop,
            'oauth.authorize',
            AuditEntry::STATUS_DENIED,
            sprintf('Refused %s (%s)', $request->client->name, RedirectUriPolicy::displayHost($request->redirectUri)),
            null,
            0,
            $ip
        ));

        return self::redirectWith($request->redirectUri, [
            'error' => 'access_denied',
            'error_description' => 'The employee refused the connection.',
            'state' => $request->state,
            'iss' => $urls->issuer(),
        ]);
    }

    /**
     * @param array<string, string|null> $params null values are left out
     */
    public static function redirectWith(string $uri, array $params): string
    {
        $query = http_build_query(array_filter($params, static fn (?string $value): bool => null !== $value), '', '&', PHP_QUERY_RFC3986);

        return $uri . (str_contains($uri, '?') ? '&' : '?') . $query;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function string(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : null;
    }

    private function auditLogin(int $idShop, string $ip, ?int $idEmployee, string $status, string $message, ?string $accountKey): void
    {
        $this->auditLog->add(new AuditEntry(null, $idEmployee, $idShop, LoginThrottle::TOOL_LOGIN, $status, $message, $accountKey, 0, $ip));
    }
}
