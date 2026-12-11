<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\CatalogStructure\TextInput;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Shared helpers of the catalog structure tests: a shop 1 "Main" next to a shop 2 "Outlet",
 * two languages (fr = 1, en = 2), and a connection that holds every right.
 */
abstract class CatalogStructureTestCase extends TestCase
{
    protected ShopLinks&MockObject $links;
    /** Where the price guard records the overrides of the business limits. */
    protected AuditLogRepository&MockObject $auditLog;
    /** @var array<string, mixed> */
    private array $configurationBackup = [];

    /** @var array<string, list<int>> shops by "table:id", [1] when not set */
    protected array $shops = [];

    protected function setUp(): void
    {
        $this->configurationBackup = \Configuration::$values;
        $this->auditLog = $this->createMock(AuditLogRepository::class);
        $this->links = $this->createMock(ShopLinks::class);
        $this->links->method('shopNames')->willReturn([1 => 'Main', 2 => 'Outlet']);
        $this->links->method('allShopIds')->willReturn([1, 2]);
        $this->links->method('shopsOf')->willReturnCallback(fn (string $table, int $id): array => $this->shops[$table . ':' . $id] ?? [1]);
        $this->links->method('isOnShop')->willReturnCallback(
            fn (string $table, int $id, int $idShop): bool => in_array($idShop, $this->shops[$table . ':' . $id] ?? [1], true)
        );
    }

    protected function tearDown(): void
    {
        \Shop::$multistore = false;
        \Configuration::$values = $this->configurationBackup;
    }

    /**
     * The business limits read from the configuration stub (50 % each when not set, as on a shop that
     * never saved them).
     */
    protected function priceGuard(): PriceGuard
    {
        return new PriceGuard(new ModuleSettings(), $this->auditLog, $this->createStub(ModuleLogger::class));
    }

    protected function scope(): ShopScope
    {
        return new ShopScope($this->links);
    }

    protected function languages(): LanguageResolver
    {
        $languages = $this->createPartialMock(LanguageResolver::class, ['languages']);
        $languages->method('languages')->willReturn([
            ['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français'],
            ['id_lang' => 2, 'iso_code' => 'en', 'name' => 'English'],
        ]);

        return $languages;
    }

    protected function texts(): TextInput
    {
        return new TextInput($this->languages());
    }

    protected function tool(ToolProviderInterface $provider, string $name): ToolDefinition
    {
        foreach ($provider->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    protected function call(ToolProviderInterface $provider, string $name, array $arguments, bool $superAdmin = false): array
    {
        $result = ($this->tool($provider, $name)->handler)(new Args($arguments), $this->context($superAdmin));
        self::assertIsArray($result);

        return $result;
    }

    protected function context(bool $superAdmin = false): AuthContext
    {
        $effective = Capability::cases();
        $employee = new \Employee();
        $employee->id = 5;
        $employee->superAdmin = $superAdmin;

        return new AuthContext(
            new Token(1, 5, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            $employee,
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }

    /**
     * Every argument of every tool is snake_case, and writes never default to a destructive mode.
     *
     * @param array<string, array{0: Capability, 1: bool, 2: bool, 3: bool}> $expected name => capability, readOnly, destructive, idempotent
     */
    protected function assertToolContracts(ToolProviderInterface $provider, array $expected): void
    {
        $names = [];
        foreach ($provider->getTools() as $tool) {
            $names[] = $tool->name;
            self::assertLessThanOrEqual(64, strlen($tool->name));
            foreach (array_keys($tool->properties) as $property) {
                self::assertMatchesRegularExpression('/^[a-z][a-z0-9]*(_[a-z0-9]+)*$/', $property, $tool->name);
            }
            self::assertArrayHasKey($tool->name, $expected);
            self::assertSame($expected[$tool->name], [$tool->capability, $tool->readOnly, $tool->destructive, $tool->idempotent], $tool->name);
            if ($tool->destructive) {
                self::assertArrayHasKey('dry_run', $tool->properties, $tool->name);
            }
        }
        self::assertSame(array_keys($expected), $names);
    }
}
