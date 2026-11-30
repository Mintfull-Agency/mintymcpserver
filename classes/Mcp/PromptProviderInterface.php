<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp;

/**
 * Implemented by a tool provider that also offers prompts.
 *
 * @api
 */
interface PromptProviderInterface
{
    /**
     * @return list<PromptDefinition>
     */
    public function getPrompts(): array;
}
