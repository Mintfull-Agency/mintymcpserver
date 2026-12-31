<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp;

use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * One MCP tool: its public contract and the right required to call it.
 * The handler receives (Args $args, AuthContext $context) and returns an associative array,
 * or a ToolOutput when the answer carries pictures.
 *
 * The right is a Capability case or an ExtensionRight declared by the module that adds the tool.
 *
 * @api
 */
final class ToolDefinition
{
    /**
     * @param array<string, mixed> $properties JSON Schema properties of the input object
     * @param list<string> $required
     * @param list<RightInterface> $alsoRequires complementary rights (e.g. personal data for addresses)
     * @param bool|null $undoable false: the history does not record this write tool (sent e-mails,
     *                            payments...); null: the default rule of History\UndoPolicy
     * @param bool $openWorld true: the tool reaches outside the shop (it downloads a file from an address
     *                       given by the caller, or e-mails a customer), announced as the MCP
     *                       openWorldHint so that a client can ask the user before the call
     * @param array<class-string, array{delete: RightInterface}> $objectRights for each ObjectModel class of
     *                                                                   the module the tool creates, the module's right to delete it, which undoing
     *                                                                   the creation requires (History\ObjectRights covers core classes only);
     *                                                                   ToolRegistry only accepts classes defined in the directory of the
     *                                                                   module of the tool's right, and rights of that module
     * @param list<string> $tables tables of the module the tool writes by SQL and reports through
     *                             History\SqlWrites, without the prefix, so that the history records
     *                             them; ToolRegistry refuses the tables of PrestaShop and those another
     *                             module declared
     * @param \Closure(\Mintfull\MintyMcpServer\Support\Args, \Mintfull\MintyMcpServer\Security\AuthContext): (array<string, mixed>|ToolOutput) $handler
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $description,
        public readonly array $properties,
        public readonly array $required,
        public readonly ?RightInterface $capability,
        public readonly \Closure $handler,
        public readonly bool $readOnly = true,
        public readonly bool $destructive = false,
        public readonly bool $idempotent = true,
        public readonly bool $logArguments = true,
        public readonly array $alsoRequires = [],
        public readonly ?bool $undoable = null,
        public readonly bool $openWorld = false,
        public readonly array $objectRights = [],
        public readonly array $tables = [],
    ) {
    }

    /**
     * The same tool with another handler, every other property kept. Meant for decorators that
     * run code around a tool (checks before the call, entries added to the answer) without
     * changing its contract: a property added to this class later is carried over here, in one place.
     *
     * @param \Closure(\Mintfull\MintyMcpServer\Support\Args, \Mintfull\MintyMcpServer\Security\AuthContext): (array<string, mixed>|ToolOutput) $handler
     */
    public function withHandler(\Closure $handler): self
    {
        return new self(
            $this->name,
            $this->title,
            $this->description,
            $this->properties,
            $this->required,
            $this->capability,
            $handler,
            $this->readOnly,
            $this->destructive,
            $this->idempotent,
            $this->logArguments,
            $this->alsoRequires,
            $this->undoable,
            $this->openWorld,
            $this->objectRights,
            $this->tables,
        );
    }

    /**
     * Every right the caller needs: the main one plus the complementary ones.
     *
     * @return list<RightInterface>
     */
    public function requiredCapabilities(): array
    {
        return array_values(array_filter(array_merge([$this->capability], $this->alsoRequires)));
    }

    /**
     * @return array<string, mixed>
     */
    public function toMcpArray(): array
    {
        $schema = [
            'type' => 'object',
            'properties' => [] === $this->properties ? new \stdClass() : $this->properties,
            'additionalProperties' => false,
        ];
        if ([] !== $this->required) {
            $schema['required'] = $this->required;
        }

        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'inputSchema' => $schema,
            'annotations' => [
                'title' => $this->title,
                'readOnlyHint' => $this->readOnly,
                'destructiveHint' => $this->destructive,
                'idempotentHint' => $this->idempotent,
                'openWorldHint' => $this->openWorld,
            ],
        ];
    }
}
