<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 2.2.0: drafts of pb_preview. The table mintymcpserver_pb_preview is created (every statement of
 * sql/install.php is idempotent). Connections, rights and settings stay as they are.
 */
function upgrade_module_2_2_0(MintyMcpServer $module): bool
{
    $queries = require __DIR__ . '/../sql/install.php';
    foreach ($queries as $query) {
        if (!Db::getInstance()->execute($query)) {
            (new ModuleLogger())->error('Upgrade 2.2.0 SQL failed: ' . Db::getInstance()->getMsgError());

            return false;
        }
    }

    return true;
}
