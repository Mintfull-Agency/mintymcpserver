<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.6.0: dry_run on the order writes and the deletes that cannot be undone, and idempotency_key on
 * order_create. Creates the table of the idempotency keys (every statement of sql/install.php is
 * idempotent). Nothing else changes: connections, rights and history stay as they are.
 */
function upgrade_module_1_6_0(MintyMcpServer $module): bool
{
    $queries = require __DIR__ . '/../sql/install.php';
    foreach ($queries as $query) {
        if (!Db::getInstance()->execute($query)) {
            (new ModuleLogger())->error('Upgrade 1.6.0 SQL failed: ' . Db::getInstance()->getMsgError());

            return false;
        }
    }

    return true;
}
