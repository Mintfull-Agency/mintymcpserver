<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.2.1: a deleted customer is removed from the change history (GDPR), whatever deletes them.
 *
 * Each history row now names the customer whose data it holds (owner_ref): the column is added,
 * filled in for the rows already kept, and the hooks the clean-up runs on are registered.
 */
function upgrade_module_1_2_1(MintyMcpServer $module): bool
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_ . 'mintymcpserver_change';
    $logger = new ModuleLogger();

    $hasColumn = (bool) $db->executeS('SHOW COLUMNS FROM `' . $table . '` LIKE \'owner_ref\'');
    if (!$hasColumn && !$db->execute('ALTER TABLE `' . $table . '` ADD `owner_ref` VARCHAR(64) NOT NULL DEFAULT \'\' AFTER `object_ref`, ADD KEY `owner` (`owner_ref`)')) {
        $logger->error('Upgrade 1.2.1 SQL failed: ' . $db->getMsgError());

        return false;
    }

    if (!mintymcpserver_1_2_1_fill_owners($db, $table)) {
        $logger->error('Upgrade 1.2.1: the owners of the history rows could not be filled in: ' . $db->getMsgError());

        return false;
    }

    if (!$module->registerHook(MintyMcpServer::HISTORY_HOOKS)) {
        $logger->error('Upgrade 1.2.1: the history hooks could not be registered.');

        return false;
    }

    return true;
}

/**
 * The rows kept before 1.2.1 get their owner from the objects still in the shop: the customer
 * itself, or the id_customer of the address, cart rule, cart... A row whose object is already gone
 * keeps no owner; it expires with the history (30 days at most).
 */
if (!function_exists('mintymcpserver_1_2_1_fill_owners')) {
    function mintymcpserver_1_2_1_fill_owners(Db $db, string $table): bool
    {
        if (!$db->execute('UPDATE `' . $table . '` SET `owner_ref` = `object_ref` WHERE `owner_ref` = \'\' AND `object_type` = \'Customer\'')) {
            return false;
        }
        $types = $db->executeS('SELECT DISTINCT `object_type` FROM `' . $table . '` WHERE `owner_ref` = \'\'');
        foreach (is_array($types) ? $types : [] as $row) {
            $class = (string) $row['object_type'];
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $class) || !class_exists($class) || !is_subclass_of($class, ObjectModel::class)) {
                continue;
            }
            $definition = ObjectModel::getDefinition($class);
            if (!is_array($definition) || !isset($definition['fields']['id_customer'], $definition['table'], $definition['primary'])) {
                continue;
            }
            $updated = $db->execute(
                'UPDATE `' . $table . '` c'
                . ' INNER JOIN `' . _DB_PREFIX_ . bqSQL((string) $definition['table']) . '` o ON (o.`' . bqSQL((string) $definition['primary']) . '` = c.`object_id`)'
                . ' SET c.`owner_ref` = CONCAT(\'Customer:\', o.`id_customer`)'
                . ' WHERE c.`owner_ref` = \'\' AND c.`object_type` = \'' . pSQL($class) . '\' AND o.`id_customer` > 0'
            );
            if (!$updated) {
                return false;
            }
        }

        return true;
    }
}
