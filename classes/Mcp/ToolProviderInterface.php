<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp;

/**
 * Implemented by every group of tools. Custom modules can add their own provider
 * through the actionMintyMcpServerRegisterTools hook (see README).
 *
 * @api
 */
interface ToolProviderInterface
{
    /**
     * @return list<ToolDefinition>
     */
    public function getTools(): array;
}
