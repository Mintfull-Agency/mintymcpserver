<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

use Mintfull\MintyMcpServer\Admin\TabPath;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\AuthenticationException;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Service\TokenIssuer;

/**
 * Turns an "Authorization: Bearer mcp_..." header into an AuthContext.
 * Every check runs on every request: nothing is trusted from a previous call.
 */
class TokenAuthenticator
{
    private const NEW_TOKEN_HINT = 'Create a token in ' . TabPath::ROOT . ', then update it in the MCP client configuration (claude mcp add ..., the Claude Desktop configuration, codex mcp add ...).';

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
                'Connect the MCP client to the shop (it opens the shop login page), or send the header "Authorization: Bearer mcp_..." with a key created in ' . TabPath::ROOT . '. If it is set, your web server may strip the Authorization header: see the module README (Apache + PHP-FPM).',
                true
            );
        }

        // Secrets carry 192 bits of entropy: looking up their SHA-256 hash is safe against timing attacks.
        $token = $this->tokens->findByHash(TokenIssuer::hash($secret));
        if (null === $token) {
            throw new AuthenticationException('This MCP token is unknown on this shop.', 401, null, null, 'Check the token was copied completely. ' . self::NEW_TOKEN_HINT);
        }

        $now = new \DateTimeImmutable();
        $this->assertNotEnded($token, $now);
        if ($token->isAccessExpired($now)) {
            // Expected every hour: the client refreshes its access token and retries.
            throw new AuthenticationException('The access token has expired.', 401, null, null, 'The MCP client renews it automatically. If the message persists, connect it to the shop again.');
        }

        $this->assertAcceptedByShop($token, $idShop, $now);

        if ([] !== $token->allowedIps && !IpMatcher::matchesAny($clientIp, $token->allowedIps)) {
            throw new AuthenticationException(
                sprintf('This MCP token cannot be used from the IP address %s.', $clientIp),
                403,
                $token->id,
                $token->idEmployee,
                'Use it from an allowed network, or create a token without IP restriction. Behind a proxy or load balancer, a super administrator must declare it in Settings > Trusted reverse proxies.'
            );
        }

        $employee = $this->ownerWithAccess($token, $idShop);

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

    /**
     * The checks of authenticate() that do not depend on the request (IP address) nor on the hourly OAuth
     * access token: whether the connection may still be used on the shop. For what a connection leaves
     * behind it, such as the link of a preview.
     *
     * @param list<RightInterface> $rights rights the connection must still have (settings, scopes and profile)
     *
     * @throws AuthenticationException
     */
    public function assertStillAllowed(Token $token, int $idShop, array $rights = []): void
    {
        $now = new \DateTimeImmutable();
        $this->assertNotEnded($token, $now);
        $this->assertAcceptedByShop($token, $idShop, $now);
        $employee = $this->ownerWithAccess($token, $idShop);
        if ([] === $rights) {
            return;
        }
        $access = $this->accessResolver->resolve($token->scopes, $employee, $idShop);
        foreach ($rights as $right) {
            if (!$access->allows($right)) {
                throw new AuthenticationException(sprintf('This connection no longer has the right %s.', $right->id()), 403, $token->id, $token->idEmployee);
            }
        }
    }

    public static function extractBearer(?string $header): ?string
    {
        if (null === $header || 1 !== preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches)) {
            return null;
        }

        return $matches[1];
    }

    private function assertNotEnded(Token $token, \DateTimeImmutable $now): void
    {
        if ($token->isRevoked()) {
            throw new AuthenticationException($token->isOAuth() ? 'This connection has been revoked.' : 'This MCP token has been revoked.', 401, $token->id, $token->idEmployee, self::renewHint($token));
        }
        if ($token->isExpired($now)) {
            throw new AuthenticationException($token->isOAuth() ? 'This connection has expired.' : 'This MCP token has expired.', 401, $token->id, $token->idEmployee, self::renewHint($token));
        }
    }

    /**
     * What the administrator set for the shop: lifetime, MCP and OAuth switches.
     */
    private function assertAcceptedByShop(Token $token, int $idShop, \DateTimeImmutable $now): void
    {
        // A maximum lifetime lowered by the administrator also applies to tokens issued before.
        $maxDays = $this->settings->maxTokenLifetimeDays($token->idShop);
        if ($maxDays > 0 && $token->createdAt->modify(sprintf('+%d days', $maxDays)) <= $now) {
            throw new AuthenticationException(
                'This MCP token is older than the maximum lifetime set by the administrator.',
                401,
                $token->id,
                $token->idEmployee,
                self::renewHint($token)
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
            throw new AuthenticationException('The MCP server is switched off on this shop.', 403, $token->id, $token->idEmployee, 'A super administrator can switch it on in ' . TabPath::SETTINGS . '.');
        }
        if ($token->isOAuth() && !$this->settings->isOAuthEnabled($idShop)) {
            throw new AuthenticationException('Connecting an MCP client with a back-office account is switched off on this shop.', 403, $token->id, $token->idEmployee, 'A super administrator can switch it on in ' . TabPath::SETTINGS . ', or use an access key.');
        }
    }

    private function ownerWithAccess(Token $token, int $idShop): \Employee
    {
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
                'The employee owning this MCP token no longer has access to the "MCP server" page.',
                403,
                $token->id,
                $token->idEmployee,
                'Ask an administrator to allow your profile in ' . TabPath::SETTINGS . ' (Who can use an AI assistant?).'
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

        return $employee;
    }

    private static function renewHint(Token $token): string
    {
        return $token->isOAuth()
            ? 'Connect the MCP client to the shop again (Claude or ChatGPT: the connector settings; Claude Code: /mcp; Codex: codex mcp login).'
            : self::NEW_TOKEN_HINT;
    }
}
