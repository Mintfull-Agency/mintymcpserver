<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.2.2: a history row also names the customer an object belonged to before the call, when the
 * call gave it to another one (former_owner_ref): the GDPR purge of either customer removes it.
 *
 * Idempotent, like the scripts before it: the column is added only when missing.
 */
function upgrade_module_1_2_2(MintyMcpServer $module): bool
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'mintymcpserver_change';

    $hasColumn = (bool) $db->executeS('SHOW COLUMNS FROM `' . $table . '` LIKE \'former_owner_ref\'');
    if (!$hasColumn && !$db->execute('ALTER TABLE `' . $table . '` ADD `former_owner_ref` VARCHAR(64) NOT NULL DEFAULT \'\' AFTER `owner_ref`, ADD KEY `former_owner` (`former_owner_ref`)')) {
        (new ModuleLogger())->error('Upgrade 1.2.2 SQL failed: ' . $db->getMsgError());

        return false;
    }

    return true;
}
