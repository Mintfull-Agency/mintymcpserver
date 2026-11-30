<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use PHPUnit\Framework\TestCase;

/**
 * Shared helpers of the catalog tool provider tests.
 */
abstract class CatalogToolsTestCase extends TestCase
{
    protected function tearDown(): void
    {
        \Shop::$multistore = false;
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
     * @param list<Capability> $without capabilities the connection does not hold
     */
    protected function context(bool $superAdmin = false, array $without = []): AuthContext
    {
        $effective = array_values(array_filter(Capability::cases(), static fn (Capability $c): bool => !in_array($c, $without, true)));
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
}
