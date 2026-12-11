<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;

/**
 * What the server reads of a tool that declares dry_run: whether it does, what it does when the
 * argument is left out, and the confirmation_token argument the registry adds to its schema.
 */
final class DryRunContract
{
    public const ARGUMENT = 'dry_run';

    private function __construct()
    {
    }

    /**
     * A tool that changes the shop and offers a dry run: its writes need the dry run's token.
     */
    public static function applies(ToolDefinition $tool): bool
    {
        return !$tool->readOnly && array_key_exists(self::ARGUMENT, $tool->properties);
    }

    /**
     * Whether a call without dry_run is a dry run: the JSON Schema "default" of the argument, which
     * every built-in tool declares (Tool\Schema::boolean()). A tool that declares none (an extension
     * tool) is taken as a dry run: the server then passes dry_run=true to the tool itself, so that it
     * never writes without the confirmation.
     */
    public static function defaultsToDryRun(ToolDefinition $tool): bool
    {
        $schema = $tool->properties[self::ARGUMENT] ?? null;

        return !is_array($schema) || !is_bool($schema['default'] ?? null) || $schema['default'];
    }

    /**
     * The tool as listed and run: confirmation_token added to its arguments and its description.
     */
    public static function withConfirmationArgument(ToolDefinition $tool): ToolDefinition
    {
        if (!self::applies($tool)) {
            return $tool;
        }
        if (array_key_exists(WriteConfirmation::ARGUMENT, $tool->properties)) {
            throw new \InvalidArgumentException(sprintf('Tool "%s": the argument "%s" is added by the MCP server to every tool that declares dry_run, it cannot be declared.', $tool->name, WriteConfirmation::ARGUMENT));
        }
        $minutes = intdiv(WriteConfirmation::TTL_SECONDS, 60);

        // A copy of the tool: this call must list every property of ToolDefinition, or the copy loses it.
        return new ToolDefinition(
            $tool->name,
            $tool->title,
            rtrim($tool->description) . sprintf(
                ' Confirmation: a dry run returns a confirmation_token; when the shop requires it, the call with dry_run=false must pass it with exactly the same arguments (single use, valid %d minutes).',
                $minutes
            ),
            $tool->properties + [WriteConfirmation::ARGUMENT => [
                'type' => 'string',
                'description' => sprintf('With dry_run=false: the confirmation_token returned by the dry run of this tool with the same arguments (single use, valid %d minutes). Ignored with dry_run=true.', $minutes),
                'maxLength' => 64,
            ]],
            $tool->required,
            $tool->capability,
            $tool->handler,
            readOnly: $tool->readOnly,
            destructive: $tool->destructive,
            idempotent: $tool->idempotent,
            logArguments: $tool->logArguments,
            alsoRequires: $tool->alsoRequires,
            undoable: $tool->undoable,
        );
    }
}
