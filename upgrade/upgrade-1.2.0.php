<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.2.0: history of the changes made through the MCP server, and their undo (change_revert).
 *
 * The two history tables are created (every statement of sql/install.php is idempotent) and the
 * hooks that report writes to the history are registered. Nothing else changes: connections and
 * rights stay as they are.
 */
function upgrade_module_1_2_0(MintyMcpServer $module): bool
{
    $queries = require __DIR__ . '/../sql/install.php';
    foreach ($queries as $query) {
        if (!Db::getInstance()->execute($query)) {
            (new ModuleLogger())->error('Upgrade 1.2.0 SQL failed: ' . Db::getInstance()->getMsgError());

            return false;
        }
    }

    if (!$module->registerHook(MintyMcpServer::HISTORY_HOOKS)) {
        (new ModuleLogger())->error('Upgrade 1.2.0: the history hooks could not be registered.');

        return false;
    }

    return true;
}
