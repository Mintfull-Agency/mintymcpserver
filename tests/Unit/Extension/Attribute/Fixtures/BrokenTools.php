<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures;

use Mcp\Capability\Attribute\McpTool;

final class BrokenTools
{
    #[McpTool(name: 'variadic')]
    public static function variadic(string ...$names): string
    {
        return implode(',', $names);
    }

    #[McpTool(name: 'object_parameter')]
    public static function objectParameter(\DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d');
    }

    #[McpTool(name: 'this name is way too long to be published by the server as an mcp tool name at all')]
    public static function longName(): string
    {
        return '';
    }

    #[McpTool(name: 'fine', description: 'Still published.')]
    public static function fine(): string
    {
        return 'ok';
    }
}
