<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Admin;

/**
 * Where the module page sits in the back office, as quoted in the hints sent to the agent and
 * in the error messages (English, like the rest of what the agent reads). One place to change
 * if the tab moves or is renamed again.
 */
final class TabPath
{
    public const ROOT = 'Advanced Parameters > MCP server';
    public const SETTINGS = self::ROOT . ' > Settings';
}
