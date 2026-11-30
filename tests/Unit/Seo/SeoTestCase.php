<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use PHPUnit\Framework\TestCase;

abstract class SeoTestCase extends TestCase
{
    protected function tearDown(): void
    {
        \Shop::$multistore = false;
        \Configuration::$values = ['PS_LANG_DEFAULT' => 1, 'PS_CURRENCY_DEFAULT' => 1, 'PS_ALLOW_HTML_IFRAME' => 0];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    protected function call(ToolProviderInterface $provider, string $name, array $arguments = [], ?\Employee $employee = null): array
    {
        $result = ($this->tool($provider, $name)->handler)(new Args($arguments), $this->context($employee));
        self::assertIsArray($result);

        return $result;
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

    protected function context(?\Employee $employee = null): AuthContext
    {
        $effective = Capability::cases();

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            $employee ?? new \Employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }

    protected static function superAdmin(): \Employee
    {
        $employee = new \Employee();
        $employee->superAdmin = true;

        return $employee;
    }
}
