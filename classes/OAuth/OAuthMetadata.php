<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Security\RightCatalog;

/**
 * Discovery documents read by MCP clients before the first connection.
 */
final class OAuthMetadata
{
    public const AUTH_METHODS = ['none', 'client_secret_post', 'client_secret_basic'];

    /**
     * OAuth 2.0 Protected Resource Metadata (RFC 9728).
     *
     * @return array<string, mixed>
     */
    public static function protectedResource(OAuthUrls $urls, string $shopName): array
    {
        return [
            'resource' => $urls->resource(),
            'authorization_servers' => [$urls->issuer()],
            'scopes_supported' => RightCatalog::ids(RightCatalog::shared()->all()),
            'bearer_methods_supported' => ['header'],
            'resource_name' => $shopName,
        ];
    }

    /**
     * OAuth 2.0 Authorization Server Metadata (RFC 8414).
     *
     * @return array<string, mixed>
     */
    public static function authorizationServer(OAuthUrls $urls): array
    {
        return [
            'issuer' => $urls->issuer(),
            'authorization_endpoint' => $urls->authorizationEndpoint(),
            'token_endpoint' => $urls->tokenEndpoint(),
            'registration_endpoint' => $urls->registrationEndpoint(),
            'revocation_endpoint' => $urls->revocationEndpoint(),
            'scopes_supported' => RightCatalog::ids(RightCatalog::shared()->all()),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => [Pkce::METHOD],
            'token_endpoint_auth_methods_supported' => self::AUTH_METHODS,
            'revocation_endpoint_auth_methods_supported' => self::AUTH_METHODS,
            'authorization_response_iss_parameter_supported' => true,
        ];
    }
}
