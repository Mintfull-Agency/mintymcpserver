<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Admin\TabPath;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\OAuthClient;
use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\OAuthClientRepository;

/**
 * OAuth 2.0 Dynamic Client Registration (RFC 7591): how an MCP client introduces itself the first time.
 * Registering grants nothing: an employee still has to log in and approve the connection.
 */
class ClientRegistrar
{
    private const MAX_REDIRECT_URIS = 10;
    private const GRANT_TYPES = ['authorization_code', 'refresh_token'];

    public function __construct(
        private readonly OAuthClientRepository $clients,
        private readonly ModuleSettings $settings,
        private readonly LoginThrottle $throttle,
        private readonly AuditLogRepository $auditLog,
    ) {
    }

    /**
     * @return array<string, mixed> registration response (RFC 7591 section 3.2.1)
     */
    public function register(mixed $metadata, int $idShop, string $ip): array
    {
        if (!$this->settings->isEnabled($idShop) || !$this->settings->isOAuthEnabled($idShop)) {
            throw new OAuthException('access_denied', 'Connecting with a back-office account is switched off on this shop. A super administrator can switch it on in ' . TabPath::SETTINGS . '.', 403);
        }
        if ($this->throttle->isRegistrationBlocked($ip)) {
            throw new OAuthException('temporarily_unavailable', 'Too many registrations from this address. Try again in an hour.', 429);
        }

        try {
            $client = $this->doRegister($metadata, $idShop, $ip);
        } catch (OAuthException $e) {
            $this->audit($idShop, $ip, AuditEntry::STATUS_INVALID, $e->getMessage());

            throw $e;
        }
        $this->audit($idShop, $ip, AuditEntry::STATUS_OK, 'Client registered: ' . $client['name']);

        if (1 === random_int(1, 20)) {
            // A week: an MCP client (Claude for one) keeps the client_id of a connector, even one that was not used right away.
            $this->clients->purgeUnused(24 * 7);
        }

        return $client['response'];
    }

    /**
     * @return array{name: string, response: array<string, mixed>}
     */
    private function doRegister(mixed $metadata, int $idShop, string $ip): array
    {
        if (!is_array($metadata) || array_is_list($metadata)) {
            throw new OAuthException('invalid_client_metadata', 'The registration request must be a JSON object.');
        }

        $redirectUris = $metadata['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || [] === $redirectUris || count($redirectUris) > self::MAX_REDIRECT_URIS || !array_is_list($redirectUris)) {
            throw new OAuthException('invalid_redirect_uri', sprintf('redirect_uris must list 1 to %d URLs.', self::MAX_REDIRECT_URIS));
        }
        if (!self::isStringList($redirectUris)) {
            throw new OAuthException('invalid_redirect_uri', 'Every redirect URI must be a string.');
        }
        // The same rule as at authorization and at the token endpoint, which refuse the client as a whole.
        $reason = RedirectUriPolicy::fromSettings($this->settings)->clientRejectionReason($redirectUris);
        if (null !== $reason) {
            throw new OAuthException('invalid_redirect_uri', $reason);
        }
        $redirectUris = array_values(array_unique($redirectUris));

        $grantTypes = $metadata['grant_types'] ?? ['authorization_code'];
        if (!self::isStringList($grantTypes) || !in_array('authorization_code', $grantTypes, true) || [] !== array_diff($grantTypes, self::GRANT_TYPES)) {
            throw new OAuthException('invalid_client_metadata', 'grant_types must contain authorization_code and may contain refresh_token only.');
        }
        $responseTypes = $metadata['response_types'] ?? ['code'];
        if (!self::isStringList($responseTypes) || ['code'] !== array_values(array_unique($responseTypes))) {
            throw new OAuthException('invalid_client_metadata', 'response_types must be ["code"].');
        }

        // RFC 7591: client_secret_basic when the client does not say.
        $authMethod = $metadata['token_endpoint_auth_method'] ?? 'client_secret_basic';
        if (!is_string($authMethod) || !in_array($authMethod, OAuthMetadata::AUTH_METHODS, true)) {
            throw new OAuthException('invalid_client_metadata', 'token_endpoint_auth_method must be one of: ' . implode(', ', OAuthMetadata::AUTH_METHODS) . '.');
        }

        $name = self::cleanName(is_string($metadata['client_name'] ?? null) ? $metadata['client_name'] : '');
        if ('' === $name) {
            $name = 'MCP client (' . RedirectUriPolicy::displayHost($redirectUris[0]) . ')';
        }

        $clientId = 'mcp-client-' . bin2hex(random_bytes(16));
        $secret = OAuthClient::AUTH_NONE === $authMethod ? null : 'mcps_' . bin2hex(random_bytes(32));
        $client = $this->clients->create($clientId, null === $secret ? null : hash('sha256', $secret), $name, $redirectUris, $authMethod, $idShop, $ip);

        $response = [
            'client_id' => $client->clientId,
            'client_id_issued_at' => time(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris,
            'grant_types' => array_values(array_unique(array_merge(['authorization_code'], $grantTypes))),
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $authMethod,
        ];
        if (null !== $secret) {
            $response['client_secret'] = $secret;
            $response['client_secret_expires_at'] = 0;
        }

        return ['name' => $client->name, 'response' => $response];
    }

    /**
     * @phpstan-assert-if-true list<string> $value
     */
    private static function isStringList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $item): bool => !is_string($item));
    }

    /**
     * The name is shown on the consent page: no markup characters, no control characters, 64 characters.
     */
    public static function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[<>={}\p{Cc}\p{Cf}]+/u', '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return mb_substr($name, 0, 64);
    }

    private function audit(int $idShop, string $ip, string $status, string $message): void
    {
        $this->auditLog->add(new AuditEntry(null, null, $idShop, LoginThrottle::TOOL_REGISTER, $status, $message, null, 0, $ip));
    }
}
