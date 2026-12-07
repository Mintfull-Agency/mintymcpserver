<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Config\ModuleSettings;

/**
 * Where an OAuth client may send the employee back with an authorization code.
 *
 * Open dynamic registration would otherwise let anybody register a look-alike "Claude" that
 * redirects to their own server: only the applications the administrator allows are accepted,
 * Claude (claude.ai, claude.com) and loopback addresses of the employee's own computer by default,
 * ChatGPT (chatgpt.com) when the administrator ticks it.
 *
 * The rules apply to registered clients too, not only to new registrations (clientRejectionReason(), at authorization
 * and at the token endpoint): tightening one refuses the clients registered under the old rules, and revokes each of
 * their connections at its next refresh. Their employees then have to remove the connector and add it again.
 */
final class RedirectUriPolicy
{
    public const CLAUDE_HOSTS = ['claude.ai', 'claude.com'];
    /** OAuth callback of Claude custom connectors (web, desktop and mobile apps), as documented by Anthropic. */
    public const CLAUDE_CALLBACK_PATH = '/api/mcp/auth_callback';
    public const CHATGPT_HOSTS = ['chatgpt.com'];
    /**
     * OAuth callback of ChatGPT custom MCP connectors, as documented by OpenAI: the stable one for an authorization
     * server returning iss (RFC 9207, which this module does), or one per connection otherwise.
     */
    public const CHATGPT_CALLBACK_PATH = '/connector_platform_oauth_redirect';
    private const CHATGPT_CALLBACK_ID_PATH = '#^/connector/oauth/[A-Za-z0-9_-]{1,128}$#';
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];
    private const MAX_LENGTH = 2000;

    /**
     * @param list<string> $extraHosts
     */
    public function __construct(
        private readonly bool $allowClaude,
        private readonly bool $allowLocal,
        private readonly array $extraHosts,
        private readonly bool $allowChatGpt = false,
    ) {
    }

    public static function fromSettings(ModuleSettings $settings): self
    {
        return new self(
            $settings->oauthAllowsClaude(),
            $settings->oauthAllowsLocalApps(),
            $settings->oauthExtraRedirectHosts(),
            $settings->oauthAllowsChatGpt()
        );
    }

    /**
     * @return string|null null when the URI is acceptable, otherwise why it is refused (English, for the client developer)
     */
    public function rejectionReason(string $uri): ?string
    {
        $parts = self::parse($uri);
        if (null === $parts) {
            return sprintf('"%s" is not an absolute URL without fragment or credentials.', mb_substr($uri, 0, 200));
        }

        if (self::isLoopback($parts)) {
            return $this->allowLocal ? null : 'Applications running on the computer (loopback redirect URIs) are not allowed on this shop.';
        }
        if ('https' !== $parts['scheme']) {
            return 'Redirect URIs must use HTTPS (or http on a loopback address).';
        }
        if (in_array($parts['host'], self::CLAUDE_HOSTS, true)) {
            if (!$this->allowClaude) {
                return 'Claude (claude.ai) is not allowed on this shop.';
            }
            // Only Claude's own callback: no other page of these domains may receive authorization codes.
            return null === $parts['port'] && self::CLAUDE_CALLBACK_PATH === $parts['path'] && '' === $parts['query']
                ? null
                : sprintf('Only https://claude.ai%s (or claude.com) is accepted for Claude.', self::CLAUDE_CALLBACK_PATH);
        }
        if (in_array($parts['host'], self::CHATGPT_HOSTS, true)) {
            if (!$this->allowChatGpt) {
                return 'ChatGPT (chatgpt.com) is not allowed on this shop. A super administrator can allow it in Advanced Parameters > MCP for Claude > Settings.';
            }
            // Only ChatGPT's connector callbacks: no other page of chatgpt.com may receive authorization codes.
            return null === $parts['port'] && '' === $parts['query'] && self::isChatGptCallbackPath($parts['path'])
                ? null
                : sprintf('Only https://chatgpt.com%s (or /connector/oauth/<callback id>) is accepted for ChatGPT.', self::CHATGPT_CALLBACK_PATH);
        }
        if (in_array($parts['host'], $this->extraHosts, true)) {
            return null;
        }

        return sprintf('The application at %s is not allowed on this shop. A super administrator can allow it in Advanced Parameters > MCP for Claude > Settings.', $parts['host']);
    }

    /**
     * Why a registered client is refused as a whole, null when every one of its redirect URIs is allowed.
     *
     * The rule of the registration, applied again at authorization and at the token endpoint: once the
     * administrator removes one of the client's applications, the client is refused until it registers
     * again, and its existing connections stop at their next refresh.
     *
     * @param list<string> $redirectUris
     */
    public function clientRejectionReason(array $redirectUris): ?string
    {
        if ([] === $redirectUris) {
            // Registration requires at least one URI: an empty list is a damaged record, never an allowed client.
            return 'The application has no registered redirect URI.';
        }
        foreach ($redirectUris as $uri) {
            $reason = $this->rejectionReason($uri);
            if (null !== $reason) {
                return $reason;
            }
        }

        return null;
    }

    /**
     * Compares the redirect URI of an authorization or token request with the registered ones:
     * exact match, except the port of loopback addresses, which native apps pick at run time (RFC 8252 section 7.3).
     *
     * @param list<string> $registered
     */
    public static function matches(string $requested, array $registered): bool
    {
        if (in_array($requested, $registered, true)) {
            return true;
        }

        $parts = self::parse($requested);
        if (null === $parts || !self::isLoopback($parts)) {
            return false;
        }

        foreach ($registered as $candidate) {
            $registeredParts = self::parse($candidate);
            if (null !== $registeredParts && self::isLoopback($registeredParts)
                && $registeredParts['scheme'] === $parts['scheme']
                && $registeredParts['host'] === $parts['host']
                && $registeredParts['path'] === $parts['path']
                && $registeredParts['query'] === $parts['query']
            ) {
                return true;
            }
        }

        return false;
    }

    public static function displayHost(string $uri): string
    {
        $parts = self::parse($uri);
        if (null === $parts) {
            return '';
        }

        return self::isLoopback($parts) ? 'localhost' : $parts['host'];
    }

    /**
     * @return array{scheme: string, host: string, port: int|null, path: string, query: string}|null
     */
    private static function parse(string $uri): ?array
    {
        if ('' === $uri || strlen($uri) > self::MAX_LENGTH || 1 === preg_match('/[\x00-\x20\x7f]/', $uri)) {
            return null;
        }

        $parts = parse_url($uri);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['https', 'http'], true)) {
            return null;
        }

        return [
            'scheme' => $scheme,
            'host' => strtolower($parts['host']),
            'port' => $parts['port'] ?? null,
            'path' => $parts['path'] ?? '',
            'query' => $parts['query'] ?? '',
        ];
    }

    /**
     * Hosts that have their own box in Settings (Claude, ChatGPT): typed in "Another application", they would have no
     * effect, since their own rules (callback path only, box ticked) always apply.
     */
    public static function isNamedApplicationHost(string $host): bool
    {
        return in_array(strtolower($host), [...self::CLAUDE_HOSTS, ...self::CHATGPT_HOSTS], true);
    }

    private static function isChatGptCallbackPath(string $path): bool
    {
        return self::CHATGPT_CALLBACK_PATH === $path || 1 === preg_match(self::CHATGPT_CALLBACK_ID_PATH, $path);
    }

    /**
     * @param array{scheme: string, host: string, port: int|null, path: string, query: string} $parts
     */
    private static function isLoopback(array $parts): bool
    {
        return 'http' === $parts['scheme'] && in_array($parts['host'], self::LOOPBACK_HOSTS, true);
    }
}
