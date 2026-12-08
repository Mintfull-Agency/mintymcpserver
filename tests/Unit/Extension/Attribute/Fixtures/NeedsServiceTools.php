<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures;

use Mcp\Capability\Attribute\McpTool;

final class NeedsServiceTools
{
    public function __construct(private readonly \Countable $service)
    {
    }

    #[McpTool(name: 'count')]
    public function count(): int
    {
        return count($this->service);
    }
}
