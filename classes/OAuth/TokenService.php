<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\OAuthClient;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\OAuthClientRepository;
use Mintfull\MintyMcpServer\Repository\OAuthCodeRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;
use Mintfull\MintyMcpServer\Service\TokenIssuer;

/**
 * Token and revocation endpoints (RFC 6749, RFC 7009, OAuth 2.1).
 *
 * Access tokens live one hour and use the same format as back-office keys, so the MCP endpoint
 * checks them exactly the same way (employee profile, settings, shop) on every call.
 * Refresh tokens rotate on every use; a refresh token presented twice revokes the connection.
 */
class TokenService
{
    public const ACCESS_TTL_SECONDS = 3600;
    public const REFRESH_PREFIX = 'mcpr_';

    /**
     * A refresh token presented again this soon after its rotation is a client sending two refreshes
     * in parallel, not a theft: refused without cutting the connection the first request renewed.
     */
    public const REPLAY_GRACE_SECONDS = 60;

    private const CLIENT_NOT_ALLOWED = 'This application is no longer allowed to connect to the shop.'
        . ' Ask the shop administrator.';

    public function __construct(
        private readonly OAuthClientRepository $clients,
        private readonly OAuthCodeRepository $codes,
        private readonly TokenRepository $tokens,
        private readonly ModuleSettings $settings,
        private readonly AccessResolver $accessResolver,
        private readonly EmployeePermissionChecker $permissionChecker,
        private readonly AuditLogRepository $auditLog,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * @param array<string, mixed> $post form fields of the token request
     *
     * @return array<string, mixed> token response (RFC 6749 section 5.1)
     */
    public function exchange(array $post, ?string $authorizationHeader, string $ip, int $idShop, OAuthUrls $urls): array
    {
        $client = $this->authenticateClient($post, $authorizationHeader);

        if (!$this->settings->isEnabled($idShop) || !$this->settings->isOAuthEnabled($idShop)) {
            throw new OAuthException('unauthorized_client', 'Connecting with a back-office account is switched off on this shop.');
        }

        return match (self::string($post, 'grant_type')) {
            'authorization_code' => $this->authorizationCode($client, $post, $ip, $idShop, $urls),
            'refresh_token' => $this->refresh($client, $post, $ip, $idShop),
            null => throw new OAuthException('invalid_request', 'grant_type is required.'),
            default => throw new OAuthException('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.'),
        };
    }

    /**
     * Token revocation (RFC 7009): unknown or foreign tokens are silently ignored.
     *
     * @param array<string, mixed> $post
     */
    public function revoke(array $post, ?string $authorizationHeader, string $ip, int $idShop): void
    {
        $client = $this->authenticateClient($post, $authorizationHeader);
        $value = self::string($post, 'token');
        if (null === $value) {
            throw new OAuthException('invalid_request', 'token is required.');
        }

        $token = null;
        if (TokenIssuer::looksLikeSecret($value)) {
            $token = $this->tokens->findByHash(TokenIssuer::hash($value));
        } elseif (self::looksLikeRefreshToken($value)) {
            $token = $this->tokens->findByRefreshHash(hash('sha256', $value));
        }

        if (null !== $token && $token->idOAuthClient === $client->id && !$token->isRevoked()) {
            $this->tokens->revoke($token->id, 0);
            $this->audit($token, $idShop, $ip, 'oauth.revoke', AuditEntry::STATUS_OK, 'Connection revoked by the application');
        }
    }

    /**
     * @param array<string, mixed> $post
     */
    private function authenticateClient(array $post, ?string $authorizationHeader): OAuthClient
    {
        $clientId = self::string($post, 'client_id');
        $secret = self::string($post, 'client_secret');

        if (null !== $authorizationHeader && 1 === preg_match('/^\s*Basic\s+([A-Za-z0-9+\/=]+)\s*$/i', $authorizationHeader, $matches)) {
            $decoded = base64_decode($matches[1], true);
            if (false === $decoded || !str_contains($decoded, ':')) {
                throw self::invalidClient();
            }
            [$basicId, $basicSecret] = explode(':', $decoded, 2);
            // RFC 6749 section 2.3.1: both parts are form-urlencoded.
            $clientId = urldecode($basicId);
            $secret = urldecode($basicSecret);
        }

        $client = null === $clientId ? null : $this->clients->findByClientId($clientId);
        if (null === $client) {
            throw self::invalidClient();
        }

        if (!$client->isPublic()
            && (null === $secret || null === $client->secretHash || !hash_equals($client->secretHash, hash('sha256', $secret)))
        ) {
            throw self::invalidClient();
        }

        return $client;
    }

    /**
     * @param array<string, mixed> $post
     *
     * @return array<string, mixed>
     */
    private function authorizationCode(OAuthClient $client, array $post, string $ip, int $idShop, OAuthUrls $urls): array
    {
        $value = self::string($post, 'code');
        if (null === $value || 1 !== preg_match('/^' . AuthorizationService::CODE_PREFIX . '[a-f0-9]{64}$/', $value)) {
            throw new OAuthException('invalid_grant', 'The authorization code is invalid.');
        }

        $code = $this->codes->findByHash(hash('sha256', $value));
        if (null === $code || $code->idClient !== $client->id || $code->idShop !== $idShop) {
            throw new OAuthException('invalid_grant', 'The authorization code is invalid.');
        }

        if ($code->used) {
            // A replayed code may have been stolen: the connection it created is cut (RFC 6749 section 4.1.2).
            if (null !== $code->idToken) {
                $this->tokens->revoke($code->idToken, 0);
                $connection = $this->tokens->findById($code->idToken);
                if (null !== $connection) {
                    $this->audit($connection, $idShop, $ip, 'oauth.token', AuditEntry::STATUS_DENIED, 'Authorization code replayed: connection revoked');
                }
            }
            $this->logger->warning('OAuth authorization code replayed', ['id_employee' => $code->idEmployee, 'ip' => $ip], $code->idEmployee);

            throw new OAuthException('invalid_grant', 'The authorization code has already been used.');
        }
        if ($code->expiresAt <= new \DateTimeImmutable()) {
            throw new OAuthException('invalid_grant', 'The authorization code has expired. Start the connection again.');
        }
        $redirectUri = self::string($post, 'redirect_uri');
        // A client with a single registered URI may omit it at /authorize, and then at /token too.
        if (null === $redirectUri && [$code->redirectUri] === $client->redirectUris) {
            $redirectUri = $code->redirectUri;
        }
        if ($redirectUri !== $code->redirectUri) {
            throw new OAuthException('invalid_grant', 'redirect_uri does not match the authorization request.');
        }
        $verifier = self::string($post, 'code_verifier');
        if (null === $verifier || !Pkce::verify($verifier, $code->codeChallenge)) {
            throw new OAuthException('invalid_grant', 'The PKCE code_verifier does not match the code_challenge.');
        }
        $resource = self::string($post, 'resource');
        if (null !== $resource && !$urls->isThisResource($resource)) {
            throw new OAuthException('invalid_target', 'The resource parameter does not designate the MCP server of this shop.');
        }
        // After the redirect URI and PKCE checks: whoever holds a code without its verifier learns nothing more.
        $rejection = $this->clientRejection($client);
        if (null !== $rejection) {
            $this->logger->info('OAuth authorization code refused: application no longer allowed', [
                'id_employee' => $code->idEmployee,
                'client' => $client->name,
                'reason' => $rejection,
            ]);

            throw new OAuthException('invalid_grant', self::CLIENT_NOT_ALLOWED);
        }

        if (!$this->codes->consume($code->id)) {
            throw new OAuthException('invalid_grant', 'The authorization code has already been used.');
        }

        $employee = $this->employeeAllowedToConnect($code->idEmployee, $idShop);
        // Rights removed from the profile since the approval are not carried over.
        $scopes = RightCatalog::intersect($code->scopes, $this->accessResolver->grantableCapabilities($employee, $idShop));
        if ([] === $scopes) {
            throw new OAuthException('invalid_grant', 'The employee no longer holds any of the approved rights.');
        }

        $maxDays = $this->settings->maxTokenLifetimeDays($idShop);
        $now = new \DateTimeImmutable();
        $access = TokenIssuer::generateSecret();
        $refresh = self::generateRefreshToken();
        $accessExpiresAt = $now->modify(sprintf('+%d seconds', self::ACCESS_TTL_SECONDS));

        $idToken = $this->tokens->createOAuthConnection(
            (int) $employee->id,
            $idShop,
            $client->name,
            $client->id,
            $scopes,
            TokenIssuer::hash($access),
            $accessExpiresAt,
            hash('sha256', $refresh),
            $maxDays > 0 ? $now->modify(sprintf('+%d days', $maxDays)) : null
        );
        $this->codes->linkToken($code->id, $idToken);
        $this->clients->touch($client->id);

        $connection = $this->tokens->findById($idToken);
        if (null !== $connection) {
            $this->audit($connection, $idShop, $ip, 'oauth.token', AuditEntry::STATUS_OK, 'Connection created for ' . $client->name);
        }
        $this->logger->info('OAuth connection created', ['id_token' => $idToken, 'id_employee' => (int) $employee->id, 'client' => $client->name]);

        return self::response($access, $refresh, $scopes);
    }

    /**
     * @param array<string, mixed> $post
     *
     * @return array<string, mixed>
     */
    private function refresh(OAuthClient $client, array $post, string $ip, int $idShop): array
    {
        $value = self::string($post, 'refresh_token');
        if (null === $value || !self::looksLikeRefreshToken($value)) {
            throw new OAuthException('invalid_grant', 'The refresh token is invalid.');
        }
        $hash = hash('sha256', $value);

        $token = $this->tokens->findByRefreshHash($hash);
        if (null === $token) {
            $replayed = $this->tokens->findByPreviousRefreshHash($hash);
            if (null !== $replayed && !$replayed->isRevoked() && $replayed->idOAuthClient === $client->id
                && !self::rotatedWithin($replayed, self::REPLAY_GRACE_SECONDS)
            ) {
                // Rotation means the old token was replaced: whoever presents it again is not the legitimate client, or both are.
                $this->tokens->revoke($replayed->id, 0);
                $this->audit($replayed, $idShop, $ip, 'oauth.refresh', AuditEntry::STATUS_DENIED, 'Refresh token replayed: connection revoked');
                $this->logger->warning('OAuth refresh token replayed, connection revoked', ['id_token' => $replayed->id, 'ip' => $ip], $replayed->idEmployee);
            }

            throw new OAuthException('invalid_grant', 'The refresh token is invalid or has already been used. Connect the MCP client to the shop again.');
        }

        $now = new \DateTimeImmutable();
        if ($token->idOAuthClient !== $client->id || $token->idShop !== $idShop) {
            throw new OAuthException('invalid_grant', 'The refresh token is invalid.');
        }
        if ($token->isRevoked() || $token->isExpired($now)) {
            throw new OAuthException('invalid_grant', 'This connection has been revoked or has expired. Connect the MCP client to the shop again.');
        }
        $rejection = $this->clientRejection($client);
        if (null !== $rejection) {
            // The administrator removed this application from the allowed ones since the connection was made.
            // Revoked rather than only refused: on invalid_grant the client discards its tokens (the MCP SDK does)
            // and never presents this refresh token again, so the connection would otherwise show as active for good.
            $this->tokens->revoke($token->id, 0);
            $this->audit(
                $token,
                $idShop,
                $ip,
                'oauth.refresh',
                AuditEntry::STATUS_DENIED,
                'Application no longer allowed, connection revoked: ' . $rejection
            );
            $this->logger->info('OAuth connection revoked: application no longer allowed', [
                'id_token' => $token->id,
                'id_employee' => $token->idEmployee,
                'client' => $client->name,
                'reason' => $rejection,
            ]);

            throw new OAuthException('invalid_grant', self::CLIENT_NOT_ALLOWED);
        }
        $maxDays = $this->settings->maxTokenLifetimeDays($idShop);
        if ($maxDays > 0 && $token->createdAt->modify(sprintf('+%d days', $maxDays)) <= $now) {
            throw new OAuthException('invalid_grant', 'This connection is older than the maximum lifetime set by the administrator. Connect the MCP client to the shop again.');
        }
        $this->employeeAllowedToConnect($token->idEmployee, $idShop);

        $scope = self::string($post, 'scope');
        $narrowed = null === $scope ? null : self::narrowedScopes($scope, $token->scopes);

        $access = TokenIssuer::generateSecret();
        $refresh = self::generateRefreshToken();
        if (!$this->tokens->rotateOAuthTokens(
            $token->id,
            $hash,
            TokenIssuer::hash($access),
            $now->modify(sprintf('+%d seconds', self::ACCESS_TTL_SECONDS)),
            hash('sha256', $refresh),
            $narrowed
        )) {
            throw new OAuthException('invalid_grant', 'The refresh token has just been used by another request.');
        }
        $this->audit($token, $idShop, $ip, 'oauth.refresh', AuditEntry::STATUS_OK, null);

        return self::response($access, $refresh, $narrowed ?? $token->scopes);
    }

    /**
     * Scopes a refresh request asks to keep, or null to keep the stored ones as they are.
     *
     * Clients often resend the scope string they were given. When it names a right this request does
     * not know (its module is uninstalled, or failed in its hook) and every other approved right, the
     * stored scopes are kept: a right of a module missing for a moment must not be dropped for good.
     *
     * @param list<RightInterface> $approved
     *
     * @return list<RightInterface>|null
     *
     * @throws OAuthException when the request asks for a right that was not approved, or for none
     */
    public static function narrowedScopes(string $scope, array $approved): ?array
    {
        $values = preg_split('/\s+/', trim($scope)) ?: [];
        $requested = RightCatalog::resolve($values);
        if ([] === $requested || count(RightCatalog::intersect($requested, $approved)) !== count($requested)) {
            throw new OAuthException('invalid_scope', 'A refresh can only keep or reduce the approved rights.');
        }

        $namesUnknownRight = count(array_unique($values)) > count($requested);

        // Every requested right is approved: as many as the approved ones means the same set.
        return $namesUnknownRight && count($requested) === count($approved) ? null : $requested;
    }

    /**
     * The access token is issued at each rotation: its expiry minus its lifetime is the rotation time.
     */
    private static function rotatedWithin(Token $token, int $seconds): bool
    {
        if (null === $token->accessExpiresAt) {
            return false;
        }
        $rotatedAt = $token->accessExpiresAt->getTimestamp() - self::ACCESS_TTL_SECONDS;

        return time() - $rotatedAt < $seconds;
    }

    /**
     * Why the applications allowed in the settings refuse this client now, null when it is allowed.
     *
     * Checked again at the token endpoint so that unticking an application also stops the connections
     * it already has: at their next refresh, within the lifetime of an access token.
     */
    private function clientRejection(OAuthClient $client): ?string
    {
        return RedirectUriPolicy::fromSettings($this->settings)->clientRejectionReason($client->redirectUris);
    }

    private function employeeAllowedToConnect(int $idEmployee, int $idShop): \Employee
    {
        $employee = new \Employee($idEmployee);
        if (!\Validate::isLoadedObject($employee) || !$employee->active) {
            throw new OAuthException('invalid_grant', 'The employee account is disabled or deleted.');
        }
        if (!$this->permissionChecker->canUseMcp($employee) || !$this->permissionChecker->canAccessShop($employee, $idShop)) {
            throw new OAuthException('invalid_grant', 'The employee is no longer allowed to use MCP on this shop.');
        }

        return $employee;
    }

    /**
     * @param list<RightInterface> $scopes
     *
     * @return array<string, mixed>
     */
    private static function response(#[\SensitiveParameter] string $access, #[\SensitiveParameter] string $refresh, array $scopes): array
    {
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL_SECONDS,
            'refresh_token' => $refresh,
            'scope' => implode(' ', RightCatalog::ids($scopes)),
        ];
    }

    public static function generateRefreshToken(): string
    {
        return self::REFRESH_PREFIX . bin2hex(random_bytes(32));
    }

    public static function looksLikeRefreshToken(string $value): bool
    {
        return 1 === preg_match('/^' . self::REFRESH_PREFIX . '[a-f0-9]{64}$/', $value);
    }

    private static function invalidClient(): OAuthException
    {
        return new OAuthException('invalid_client', 'Client authentication failed. In your AI assistant, remove the connector and add it again.', 401);
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function string(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : null;
    }

    private function audit(Token $token, int $idShop, string $ip, string $event, string $status, ?string $message): void
    {
        $this->auditLog->add(new AuditEntry($token->id, $token->idEmployee, $idShop, $event, $status, $message, null, 0, $ip));
    }
}
