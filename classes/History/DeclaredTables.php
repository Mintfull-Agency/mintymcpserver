<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * The module tables the extension tools of this request declared (ToolDefinition::$tables), set by
 * ToolRegistry. SqlWrites uses it to tell a write of another tool's table, made by a hook during this
 * call (ignored, as every write of a hook of another module), from a table no tool declared (the call
 * is then marked as not undoable).
 */
final class DeclaredTables
{
    /** @var array<string, string> table => module */
    private static array $tables = [];

    /**
     * @param array<string, string> $tables table => module
     */
    public static function set(array $tables): void
    {
        self::$tables = $tables;
    }

    public static function has(string $table): bool
    {
        return isset(self::$tables[$table]);
    }
}
