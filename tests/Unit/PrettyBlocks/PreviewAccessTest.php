<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewAccess;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewStore;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\TokenAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A draft of connection 7, on shop 1, opened with the real TokenAuthenticator.
 */
final class PreviewAccessTest extends TestCase
{
    private const KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}>
     */
    public static function connections(): iterable
    {
        yield 'access key in use' => [[], [], true];
        yield 'OAuth connection' => [['source' => Token::SOURCE_OAUTH, 'accessExpiresAt' => new \DateTimeImmutable('+1 hour')], [], true];
        yield 'OAuth access token to renew: the connection itself goes on' => [['source' => Token::SOURCE_OAUTH, 'accessExpiresAt' => new \DateTimeImmutable('-1 minute')], [], true];
        yield 'limited to other IP addresses: the user opens the link, not the client' => [['allowedIps' => ['203.0.113.9']], [], true];
        yield 'revoked' => [['revokedAt' => new \DateTimeImmutable('-1 minute')], [], false];
        yield 'expired' => [['expiresAt' => new \DateTimeImmutable('-1 minute')], [], false];
        yield 'connection of another shop' => [['idShop' => 2], [], false];
        yield 'older than the maximum lifetime' => [[], ['maxDays' => 5], false];
        yield 'MCP switched off on the shop' => [[], ['enabled' => false], false];
        yield 'OAuth switched off' => [['source' => Token::SOURCE_OAUTH], ['oauth' => false], false];
        yield 'employee deleted' => [['idEmployee' => 0], [], false];
        yield 'employee without access to MCP' => [[], ['canUseMcp' => false], false];
        yield 'employee without access to the shop' => [[], ['canAccessShop' => false], false];
    }

    /**
     * @param array<string, mixed> $token
     * @param array<string, mixed> $shop
     */
    #[DataProvider('connections')]
    public function testOpen_FollowsTheConnectionThatMadeTheDraft(array $token, array $shop, bool $opens): void
    {
        $token = new Token(...$token + [
            'id' => 7, 'idEmployee' => 3, 'idShop' => 1, 'name' => 'test', 'prefix' => 'mcp_test', 'scopes' => [], 'allowedIps' => [],
            'expiresAt' => null, 'lastUsedAt' => null, 'lastUsedIp' => null, 'revokedAt' => null, 'createdAt' => new \DateTimeImmutable('-10 days'),
        ]);
        $tokens = $this->createMock(TokenRepository::class);
        $tokens->method('findById')->with(7)->willReturn($token);
        // Opening a link is not a use of the connection.
        $tokens->expects(self::never())->method('touch');

        self::assertSame($opens, null !== $this->access($tokens, $shop)->open(self::KEY, 1));
    }

    public function testOpen_ConnectionDeleted_ReturnsNull(): void
    {
        $tokens = $this->createStub(TokenRepository::class);
        $tokens->method('findById')->willReturn(null);

        self::assertNull($this->access($tokens, [])->open(self::KEY, 1));
    }

    public function testOpen_UnknownKey_NeverLooksForAConnection(): void
    {
        $tokens = $this->createMock(TokenRepository::class);
        $tokens->expects(self::never())->method('findById');

        self::assertNull($this->access($tokens, [])->open(str_repeat('b', 48), 1));
    }

    /**
     * @param array<string, mixed> $shop
     */
    private function access(TokenRepository $tokens, array $shop): PreviewAccess
    {
        $previews = $this->createStub(PreviewStore::class);
        $previews->method('find')->willReturnCallback(static fn (string $key, int $idShop): ?array => self::KEY === $key ? [
            'id_shop' => $idShop, 'id_lang' => 1, 'id_token' => 7, 'zone' => 'displayHome', 'blocks' => [], 'expires_at' => new \DateTimeImmutable('+1 hour'),
        ] : null);
        $settings = $this->createStub(ModuleSettings::class);
        $settings->method('isEnabled')->willReturn($shop['enabled'] ?? true);
        $settings->method('isOAuthEnabled')->willReturn($shop['oauth'] ?? true);
        $settings->method('maxTokenLifetimeDays')->willReturn($shop['maxDays'] ?? 0);
        $permissions = $this->createStub(EmployeePermissionChecker::class);
        $permissions->method('canUseMcp')->willReturn($shop['canUseMcp'] ?? true);
        $permissions->method('canAccessShop')->willReturn($shop['canAccessShop'] ?? true);

        return new PreviewAccess(
            $previews,
            $tokens,
            new TokenAuthenticator($tokens, new AccessResolver($settings, $permissions), $permissions, $settings),
            $this->createStub(ModuleLogger::class)
        );
    }
}
