<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

/**
 * Public URLs of the MCP server and of its OAuth authorization server for one shop.
 *
 * With friendly URLs (the normal case) every URL lives under {shop}/module/mintymcpserver/, without
 * language prefix, so that the address displayed in the back office is the one the MCP client keeps.
 * The issuer is {shop}/module/mintymcpserver: clients find its metadata at
 * {issuer}/.well-known/openid-configuration (always routable) or under the domain root /.well-known/
 * (routed by moduleRoutes when the web server hands /.well-known/ to PrestaShop).
 */
final class OAuthUrls
{
    public const MODULE_PATH = 'module/mintymcpserver';

    /**
     * @param string $shopBaseUrl shop URL with trailing slash, e.g. https://www.shop.fr/ or https://host/boutique/
     * @param \Closure(string, array<string, string>): string|null $legacyLink module link builder when friendly URLs are off
     */
    public function __construct(
        private readonly string $shopBaseUrl,
        private readonly bool $friendlyUrls,
        private readonly ?\Closure $legacyLink = null,
    ) {
    }

    public static function forShop(int $idShop): self
    {
        $link = \Context::getContext()->link;
        $base = rtrim((string) $link->getBaseLink($idShop), '/') . '/';

        return new self(
            $base,
            (bool) \Configuration::get('PS_REWRITING_SETTINGS', null, null, $idShop),
            static fn (string $controller, array $params): string => (string) $link->getModuleLink(
                'mintymcpserver',
                $controller,
                $params,
                null,
                (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop),
                $idShop
            )
        );
    }

    public function friendlyUrls(): bool
    {
        return $this->friendlyUrls;
    }

    /**
     * The MCP endpoint, which is also the OAuth protected resource identifier (RFC 8707).
     */
    public function resource(): string
    {
        return $this->endpoint('mcp');
    }

    public function issuer(): string
    {
        return $this->shopBaseUrl . self::MODULE_PATH;
    }

    public function authorizationEndpoint(): string
    {
        return $this->endpoint('authorize');
    }

    public function tokenEndpoint(): string
    {
        return $this->endpoint('token');
    }

    public function registrationEndpoint(): string
    {
        return $this->endpoint('register');
    }

    public function revocationEndpoint(): string
    {
        return $this->endpoint('revoke');
    }

    /**
     * Protected resource metadata (RFC 9728), announced in the WWW-Authenticate header of the MCP endpoint.
     */
    public function resourceMetadata(): string
    {
        return $this->friendlyUrls
            ? $this->issuer() . '/.well-known/oauth-protected-resource'
            : $this->legacy('wellknown', ['document' => 'resource']);
    }

    public function authorizationServerMetadata(): string
    {
        return $this->friendlyUrls
            ? $this->issuer() . '/.well-known/oauth-authorization-server'
            : $this->legacy('wellknown', ['document' => 'server']);
    }

    /**
     * Whether a "resource" parameter (RFC 8707) designates this MCP server. The same endpoint is
     * also reachable with a language prefix (/fr/module/...) on multilingual shops.
     */
    public function isThisResource(string $resource): bool
    {
        $resource = rtrim($resource, '/');
        if ($resource === $this->resource()) {
            return true;
        }

        $quotedBase = preg_quote($this->shopBaseUrl, '#');

        return 1 === preg_match('#^' . $quotedBase . '[a-z]{2}(?:-[a-z]{2})?/' . preg_quote(self::MODULE_PATH, '#') . '/mcp$#i', $resource);
    }

    private function endpoint(string $controller): string
    {
        return $this->friendlyUrls
            ? $this->shopBaseUrl . self::MODULE_PATH . '/' . $controller
            : $this->legacy($controller, []);
    }

    /**
     * @param array<string, string> $params
     */
    private function legacy(string $controller, array $params): string
    {
        if (null === $this->legacyLink) {
            $query = http_build_query(['fc' => 'module', 'module' => 'mintymcpserver', 'controller' => $controller] + $params);

            return $this->shopBaseUrl . 'index.php?' . $query;
        }

        return ($this->legacyLink)($controller, $params);
    }
}
