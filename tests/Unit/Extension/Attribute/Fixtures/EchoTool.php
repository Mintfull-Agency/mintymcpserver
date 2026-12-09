<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures;

use Mcp\Capability\Attribute\McpTool;

/**
 * The attribute written twice, on the class and on __invoke(): one tool.
 */
#[McpTool(name: 'echo', description: 'Echo a text.')]
final class EchoTool
{
    #[McpTool(name: 'echo', description: 'Echo a text.')]
    public function __invoke(string $text): string
    {
        return $text;
    }
}
