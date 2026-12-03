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
 * A failure is logged and never blocks the upgrade: the right is a convenience, and saving the
 * Settings grants it again to every allowed profile (McpAdminController::saveProfileAccess()).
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

    $db = Db::getInstance();
    $profiles = $db->executeS(
        'SELECT DISTINCT a.`id_profile`'
        . ' FROM `' . _DB_PREFIX_ . 'access` a'
        . ' INNER JOIN `' . _DB_PREFIX_ . 'authorization_role` r ON (r.`id_authorization_role` = a.`id_authorization_role`)'
        . ' WHERE r.`slug` = \'' . pSQL(EmployeePermissionChecker::MCP_TAB_ROLE) . '\''
        . ' AND a.`id_profile` != ' . (int) _PS_ADMIN_PROFILE_
    );
    if (!is_array($profiles)) {
        $logger->error('Upgrade 1.2.3: the allowed profiles could not be read, edit was not granted (save the Settings to grant it): ' . $db->getMsgError());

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
        $logger->warning('Upgrade 1.2.3: edit could not be granted to ' . $failed . ' profile(s). Save the Settings (Advanced Parameters > MCP for Claude) to grant it.');
    }

    return true;
}
