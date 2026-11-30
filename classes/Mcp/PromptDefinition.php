<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp;

use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * One MCP prompt: a ready-made instruction the user picks in the AI client (a "/" command in Claude),
 * shown only when the connection holds every right its steps need.
 *
 * @api
 */
final class PromptDefinition
{
    /**
     * @param list<array{name: string, description: string, required: bool}> $arguments
     * @param list<RightInterface> $capabilities
     * @param \Closure(array<string, string>, \Mintfull\MintyMcpServer\Security\AuthContext): string $builder returns the user message
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $arguments,
        public readonly array $capabilities,
        public readonly \Closure $builder,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toMcpArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'arguments' => $this->arguments,
        ];
    }
}
