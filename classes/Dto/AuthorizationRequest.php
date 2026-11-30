<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * A validated /authorize request: the client and redirect URI can be trusted from here on.
 */
final class AuthorizationRequest
{
    /**
     * @param list<RightInterface>|null $requestedScopes null when the client did not ask for specific scopes
     */
    public function __construct(
        public readonly OAuthClient $client,
        public readonly string $redirectUri,
        public readonly ?string $state,
        public readonly string $codeChallenge,
        public readonly ?string $resource,
        public readonly ?array $requestedScopes,
        public readonly int $idShop,
    ) {
    }

    /**
     * Ties the login cookie to this shop, client and redirect URI: the cookie secret is the same for
     * every shop of the install, so a login made under another shop's policy (e.g. without its
     * e-mail code) must not be accepted here.
     */
    public function fingerprint(): string
    {
        return hash('sha256', $this->idShop . '|' . $this->client->clientId . '|' . $this->redirectUri);
    }
}
