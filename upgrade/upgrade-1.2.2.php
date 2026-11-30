<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

// Skipped by PHP when PrestaShop already ran it in this upgrade (from 1.2.0 or before).
require_once __DIR__ . '/upgrade-1.2.1.php';

/**
 * 1.2.2: a history row also names the customer an object belonged to before the call, when the
 * call gave it to another one (former_owner_ref): the GDPR purge of either customer removes it.
 *
 * Idempotent, like the scripts before it: the column is added only when missing.
 */
function upgrade_module_1_2_2(MintyMcpServer $module): bool
{
    // An early 1.2.1 build only registered hooks: on a shop that ran it, owner_ref and the GDPR
    // hook are missing, and PrestaShop does not run upgrade-1.2.1.php again. Its steps are
    // idempotent: they are run again, and former_owner_ref is placed after owner_ref.
    if (!upgrade_module_1_2_1($module)) {
        return false;
    }

    return mintymcpserver_1_2_2_add_former_owner(Db::getInstance(), _DB_PREFIX_ . 'mintymcpserver_change', new ModuleLogger());
}

if (!function_exists('mintymcpserver_1_2_2_add_former_owner')) {
    function mintymcpserver_1_2_2_add_former_owner(Db $db, string $table, ModuleLogger $logger): bool
    {
        $hasColumn = (bool) $db->executeS('SHOW COLUMNS FROM `' . $table . '` LIKE \'former_owner_ref\'');
        if (!$hasColumn && !$db->execute('ALTER TABLE `' . $table . '` ADD `former_owner_ref` VARCHAR(64) NOT NULL DEFAULT \'\' AFTER `owner_ref`, ADD KEY `former_owner` (`former_owner_ref`)')) {
            $logger->error('Upgrade 1.2.2 SQL failed: ' . $db->getMsgError());

            return false;
        }

        return true;
    }
}
