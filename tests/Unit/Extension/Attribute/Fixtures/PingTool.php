<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures;

use Mcp\Capability\Attribute\McpTool;

/**
 * Invokable class with the attribute of the MCP PHP SDK, without annotations: a write tool.
 */
#[McpTool(name: 'ping', description: 'Ping the shop.')]
final class PingTool
{
    public function __invoke(): string
    {
        return 'pong';
    }
}
