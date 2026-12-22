<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

/**
 * A tool another module declares with an #[McpTool] attribute (MCP PHP SDK, php-mcp/server or
 * ps_mcp_server's #[PsMcpTool]) on one of its methods, as read by AttributeReader.
 *
 * @internal
 */
final class AttributeTool
{
    /**
     * @param string $module technical name of the module that declares the tool
     * @param class-string $class
     * @param string $name tool name as published by this server ("<module>_<name>")
     * @param array<string, array<string, mixed>> $properties JSON Schema of each argument
     * @param list<string> $required
     * @param array<string, mixed> $meta the attribute's "meta" (minty/right, minty/log_arguments, minty/undoable...)
     * @param bool $openWorld the tool reaches outside the shop (MCP openWorldHint)
     */
    public function __construct(
        public readonly string $module,
        public readonly string $class,
        public readonly string $method,
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $properties,
        public readonly array $required,
        public readonly bool $readOnly,
        public readonly bool $destructive,
        public readonly bool $idempotent,
        public readonly array $meta,
        public readonly bool $openWorld = false,
    ) {
    }
}
