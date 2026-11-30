<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\TestCase;

/**
 * Shared helpers of the shop administration tool tests: a context on shop 1, calls by tool name.
 */
abstract class ShopAdminTestCase extends TestCase
{
    protected function tearDown(): void
    {
        \Shop::$multistore = false;
    }

    abstract protected function provider(): ToolProviderInterface;

    protected function tool(string $name): ToolDefinition
    {
        foreach ($this->provider()->getTools() as $tool) {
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
    protected function call(string $name, array $arguments = [], ?\Employee $employee = null): array
    {
        $result = ($this->tool($name)->handler)(new Args($arguments), $this->context($employee ?? new \Employee()));
        self::assertIsArray($result);

        return $result;
    }

    /**
     * @param array{0: Capability, 1: bool, 2: bool, 3: bool} $expected capability, readOnly, destructive, idempotent
     */
    protected function assertAnnotations(string $name, array $expected): void
    {
        $tool = $this->tool($name);

        self::assertSame($expected, [$tool->capability, $tool->readOnly, $tool->destructive, $tool->idempotent]);
        foreach (array_keys($tool->properties) as $property) {
            self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $property, $name);
        }
    }

    private function context(\Employee $employee): AuthContext
    {
        $effective = Capability::cases();

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            $employee,
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
