<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\IssuedToken;
use Mintfull\MintyMcpServer\Exception\TokenIssueException;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\IpMatcher;
use Mintfull\MintyMcpServer\Security\RightCatalog;

/**
 * Issues personal tokens. An employee can only issue a token for themself,
 * with capabilities they hold right now and the administrator allows.
 */
class TokenIssuer
{
    public const SECRET_PREFIX = 'mcp_';
    private const PREFIX_DISPLAY_LENGTH = 12;

    public function __construct(
        private readonly TokenRepository $tokens,
        private readonly AccessResolver $accessResolver,
        private readonly ModuleSettings $settings,
    ) {
    }

    /**
     * @param list<string> $requestedScopes
     */
    public function issue(
        \Employee $employee,
        int $idShop,
        string $name,
        array $requestedScopes,
        int $lifetimeDays,
        ?string $allowedIpsRaw,
    ): IssuedToken {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > 64) {
            throw new TokenIssueException('The token name is required (64 characters maximum).');
        }

        $scopes = RightCatalog::resolve($requestedScopes);
        if ([] === $scopes) {
            throw new TokenIssueException('Select at least one capability.');
        }

        $grantable = RightCatalog::ids($this->accessResolver->grantableCapabilities($employee, $idShop));
        foreach ($scopes as $scope) {
            if (!in_array($scope->id(), $grantable, true)) {
                throw new TokenIssueException('You cannot grant the capability "%capability%".', ['%capability%' => $scope->id()]);
            }
        }

        $maxDays = $this->settings->maxTokenLifetimeDays($idShop);
        if ($lifetimeDays < 0 || (0 === $lifetimeDays && $maxDays > 0) || ($maxDays > 0 && $lifetimeDays > $maxDays)) {
            throw new TokenIssueException('The token lifetime cannot exceed %days% days.', ['%days%' => $maxDays]);
        }

        $allowedIps = IpMatcher::parseList($allowedIpsRaw);
        foreach ($allowedIps as $rule) {
            if (!IpMatcher::isValidRule($rule)) {
                throw new TokenIssueException('Invalid IP address or range: %rule%', ['%rule%' => $rule]);
            }
        }
        if (strlen(implode(',', $allowedIps)) > 255) {
            throw new TokenIssueException('The IP allow list is too long (255 characters maximum).');
        }

        $secret = self::generateSecret();
        $expiresAt = 0 === $lifetimeDays ? null : (new \DateTimeImmutable())->modify(sprintf('+%d days', $lifetimeDays));

        $id = $this->tokens->create(
            (int) $employee->id,
            $idShop,
            $name,
            substr($secret, 0, self::PREFIX_DISPLAY_LENGTH),
            self::hash($secret),
            $scopes,
            $allowedIps,
            $expiresAt
        );

        $token = $this->tokens->findById($id);
        if (null === $token) {
            throw new \RuntimeException('The MCP token was stored but cannot be read back.');
        }

        return new IssuedToken($token, $secret);
    }

    public static function generateSecret(): string
    {
        return self::SECRET_PREFIX . bin2hex(random_bytes(24));
    }

    public static function hash(#[\SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    public static function looksLikeSecret(string $value): bool
    {
        return 1 === preg_match('/^' . self::SECRET_PREFIX . '[a-f0-9]{48}$/', $value);
    }
}
