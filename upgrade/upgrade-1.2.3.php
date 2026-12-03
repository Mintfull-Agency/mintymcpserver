<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.2.3: a profile allowed in Settings also holds edit on the MCP page, the right the History page
 * asks to undo a change (#8). Settings grant it since 1.2.3; this script grants it to the profiles
 * allowed before, so they need no new save of the Settings.
 *
 * Idempotent: Access::addAccess() inserts with INSERT IGNORE.
 *
 * A missing ROLE_MOD_TAB_ADMINMINTYMCPSERVER_UPDATE role is recreated first: without it, neither this
 * script nor the Settings nor Team > Permissions can grant edit.
 *
 * A failure, SQL exceptions of dev mode included, is logged and never blocks the upgrade: the right
 * is a convenience, and saving the Settings grants it again to every allowed profile
 * (McpAdminController::saveProfileAccess()).
 */
function upgrade_module_1_2_3(MintyMcpServer $module): bool
{
    $logger = new ModuleLogger();
    $idTab = (int) Tab::getIdFromClassName(MintyMcpServer::ADMIN_TAB);
    if ($idTab <= 0) {
        // No page, no profile allowed on it: nothing to grant.
        $logger->warning('Upgrade 1.2.3: the ' . MintyMcpServer::ADMIN_TAB . ' tab was not found, no right granted.');

        return true;
    }

    $howToFix = 'Save the Settings (Advanced Parameters > MCP for Claude) to grant it.';
    $db = Db::getInstance();

    // Access::updateLgcAccess() throws when the UPDATE role is missing, and so do the Settings and
    // Team > Permissions, which call it too: recreate the role like Tab::initAccess() does, without
    // the rights initAccess() also grants.
    $updateRole = Access::sluggifyTab(['class_name' => MintyMcpServer::ADMIN_TAB], 'UPDATE');
    try {
        $roleExists = (bool) $db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'authorization_role` WHERE `slug` = \'' . pSQL($updateRole) . '\'', false);
        if (!$roleExists && $db->execute('INSERT INTO `' . _DB_PREFIX_ . 'authorization_role` (`slug`) VALUES (\'' . pSQL($updateRole) . '\')')) {
            $logger->warning('Upgrade 1.2.3: the missing ' . $updateRole . ' role was recreated.');
        } elseif (!$roleExists) {
            $logger->error('Upgrade 1.2.3: the missing ' . $updateRole . ' role could not be recreated: ' . $db->getMsgError());
        }
    } catch (Exception $e) {
        // The grants below fail and are logged one by one.
        $logger->error('Upgrade 1.2.3: the ' . $updateRole . ' role could not be checked: ' . $e->getMessage());
    }

    $profiles = null;
    $readError = '';
    try {
        $profiles = $db->executeS(
            'SELECT DISTINCT a.`id_profile`'
            . ' FROM `' . _DB_PREFIX_ . 'access` a'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'authorization_role` r ON (r.`id_authorization_role` = a.`id_authorization_role`)'
            . ' WHERE r.`slug` = \'' . pSQL(EmployeePermissionChecker::MCP_TAB_ROLE) . '\''
            . ' AND a.`id_profile` != ' . (int) _PS_ADMIN_PROFILE_
        );
        if (!is_array($profiles)) {
            $readError = $db->getMsgError();
        }
    } catch (Exception $e) {
        // In dev mode (_PS_DEBUG_SQL_), Db throws PrestaShopDatabaseException instead of returning false.
        $readError = $e->getMessage();
    }
    if (!is_array($profiles)) {
        $logger->error('Upgrade 1.2.3: the allowed profiles could not be read, edit was not granted (' . $readError . '). ' . $howToFix);

        return true;
    }

    $access = new Access();
    $failed = 0;
    foreach ($profiles as $row) {
        $idProfile = (int) $row['id_profile'];
        try {
            $result = $access->updateLgcAccess($idProfile, $idTab, 'edit', true, false);
        } catch (Exception $e) {
            $result = 'error: ' . $e->getMessage();
        }
        if ('ok' !== $result) {
            $logger->error('Upgrade 1.2.3: edit could not be granted to profile ' . $idProfile . ' (' . $result . ').');
            ++$failed;
        }
    }

    if ($failed > 0) {
        $logger->warning('Upgrade 1.2.3: edit could not be granted to ' . $failed . ' profile(s). ' . $howToFix);
    }

    return true;
}
