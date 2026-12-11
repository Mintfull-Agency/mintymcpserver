<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 2.1.0: confirmation tokens of the dry runs. The table mintymcpserver_write_confirmation is created
 * (every statement of sql/install.php is idempotent), and the setting that requires the tokens is
 * stored off for every shop: the clients and scripts of an existing installation keep writing as
 * before until an administrator ticks "Confirm risky writes with their simulation" in Settings.
 * Connections and rights stay as they are.
 */
function upgrade_module_2_1_0(MintyMcpServer $module): bool
{
    $queries = require __DIR__ . '/../sql/install.php';
    foreach ($queries as $query) {
        if (!Db::getInstance()->execute($query)) {
            (new ModuleLogger())->error('Upgrade 2.1.0 SQL failed: ' . Db::getInstance()->getMsgError());

            return false;
        }
    }

    // A missing value reads as off too: a failure here is logged and does not block the upgrade.
    try {
        if (!(new ModuleSettings())->keepWriteConfirmationOffAfterUpgrade()) {
            (new ModuleLogger())->error('Upgrade 2.1.0: the write confirmation setting could not be stored off on every shop; it reads as off where it is missing.');
        }
    } catch (\Throwable $e) {
        (new ModuleLogger())->error('Upgrade 2.1.0: the write confirmation setting could not be stored: ' . $e->getMessage());
    }

    return true;
}
