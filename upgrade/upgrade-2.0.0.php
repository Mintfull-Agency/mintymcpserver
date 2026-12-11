<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 2.0.0: idempotency keys of order_create. The table mintymcpserver_order_idempotency is created
 * (every statement of sql/install.php is idempotent). Nothing else changes: connections and rights
 * stay as they are.
 */
function upgrade_module_2_0_0(MintyMcpServer $module): bool
{
    $queries = require __DIR__ . '/../sql/install.php';
    foreach ($queries as $query) {
        if (!Db::getInstance()->execute($query)) {
            (new ModuleLogger())->error('Upgrade 2.0.0 SQL failed: ' . Db::getInstance()->getMsgError());

            return false;
        }
    }

    return true;
}
