<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Exception\AuthenticationException;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Service\TokenIssuer;

/**
 * Turns an "Authorization: Bearer mcp_..." header into an AuthContext.
 * Every check runs on every request: nothing is trusted from a previous call.
 */
class TokenAuthenticator
{
    public function __construct(
        private readonly TokenRepository $tokens,
        private readonly AccessResolver $accessResolver,
        private readonly EmployeePermissionChecker $permissionChecker,
        private readonly ModuleSettings $settings,
    ) {
    }

    public function authenticate(?string $authorizationHeader, string $clientIp, int $idShop): AuthContext
    {
        $secret = self::extractBearer($authorizationHeader);
        if (null === $secret || !TokenIssuer::looksLikeSecret($secret)) {
            throw new AuthenticationException(
                'No valid MCP token was received.',
                401,
                null,
                null,
                'Connect Claude to the shop (it opens the shop login page), or send the header "Authorization: Bearer mcp_..." with a key created in Advanced Parameters > MCP for Claude. If it is set, your web server may strip the Authorization header: see the module README (Apache + PHP-FPM).',
                true
            );
        }

        // Secrets carry 192 bits of entropy: looking up their SHA-256 hash is safe against timing attacks.
        $token = $this->tokens->findByHash(TokenIssuer::hash($secret));
        if (null === $token) {
            throw new AuthenticationException('This MCP token is unknown on this shop.', 401, null, null, 'Check the token was copied completely. Create a token in Advanced Parameters > MCP for Claude, then update it in Claude (claude mcp add ... or the Claude Desktop configuration).');
        }

        $now = new \DateTimeImmutable();
        $renew = $token->isOAuth()
            ? 'Connect Claude to the shop again (in Claude: the connector settings; in Claude Code: /mcp).'
            : 'Create a token in Advanced Parameters > MCP for Claude, then update it in Claude (claude mcp add ... or the Claude Desktop configuration).';
        if ($token->isRevoked()) {
            throw new AuthenticationException($token->isOAuth() ? 'This connection has been revoked.' : 'This MCP token has been revoked.', 401, $token->id, $token->idEmployee, $renew);
        }
        if ($token->isExpired($now)) {
            throw new AuthenticationException($token->isOAuth() ? 'This connection has expired.' : 'This MCP token has expired.', 401, $token->id, $token->idEmployee, $renew);
        }
        if ($token->isAccessExpired($now)) {
            // Expected every hour: the client refreshes its access token and retries.
            throw new AuthenticationException('The access token has expired.', 401, null, null, 'Claude renews it automatically. If the message persists, connect Claude to the shop again.');
        }

        // A maximum lifetime lowered by the administrator also applies to tokens issued before.
        $maxDays = $this->settings->maxTokenLifetimeDays($token->idShop);
        if ($maxDays > 0 && $token->createdAt->modify(sprintf('+%d days', $maxDays)) <= $now) {
            throw new AuthenticationException(
                'This MCP token is older than the maximum lifetime set by the administrator.',
                401,
                $token->id,
                $token->idEmployee,
                $renew
            );
        }

        if ($token->idShop !== $idShop) {
            throw new AuthenticationException(
                'This MCP token belongs to another shop.',
                403,
                $token->id,
                $token->idEmployee,
                'Use the MCP server URL shown on the token creation page of the right shop, or create a token for this shop.'
            );
        }

        if (!$this->settings->isEnabled($idShop)) {
            throw new AuthenticationException('The MCP server is switched off on this shop.', 403, $token->id, $token->idEmployee, 'A super administrator can switch it on in Advanced Parameters > MCP for Claude > Settings.');
        }
        if ($token->isOAuth() && !$this->settings->isOAuthEnabled($idShop)) {
            throw new AuthenticationException('Connecting Claude with a back-office account is switched off on this shop.', 403, $token->id, $token->idEmployee, 'A super administrator can switch it on in Advanced Parameters > MCP for Claude > Settings, or use an access key.');
        }

        if ([] !== $token->allowedIps && !IpMatcher::matchesAny($clientIp, $token->allowedIps)) {
            throw new AuthenticationException(
                sprintf('This MCP token cannot be used from the IP address %s.', $clientIp),
                403,
                $token->id,
                $token->idEmployee,
                'Use it from an allowed network, or create a token without IP restriction. Behind a proxy or load balancer, a super administrator must declare it in Settings > Trusted reverse proxies.'
            );
        }

        $employee = new \Employee($token->idEmployee);
        if (!\Validate::isLoadedObject($employee) || !$employee->active) {
            throw new AuthenticationException(
                'The employee account owning this MCP token is disabled or deleted.',
                403,
                $token->id,
                $token->idEmployee,
                'Ask an administrator to reactivate the account in Advanced Parameters > Team, or create a token with an active account.'
            );
        }

        if (!$this->permissionChecker->canUseMcp($employee)) {
            throw new AuthenticationException(
                'The employee owning this MCP token no longer has access to the "MCP for Claude" page.',
                403,
                $token->id,
                $token->idEmployee,
                'Ask an administrator to allow your profile in Advanced Parameters > MCP for Claude > Settings (Who can use Claude).'
            );
        }

        if (!$this->permissionChecker->canAccessShop($employee, $idShop)) {
            throw new AuthenticationException(
                'The employee owning this MCP token has no access to this shop.',
                403,
                $token->id,
                $token->idEmployee,
                'Ask an administrator to associate your employee account with this shop in Advanced Parameters > Team.'
            );
        }

        $this->tokens->touch($token, $clientIp);

        return new AuthContext(
            $token,
            $employee,
            $idShop,
            (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop),
            $this->accessResolver->resolve($token->scopes, $employee, $idShop),
            $clientIp
        );
    }

    public static function extractBearer(?string $header): ?string
    {
        if (null === $header || 1 !== preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches)) {
            return null;
        }

        return $matches[1];
    }
}
