<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\OAuth\LoginPageState;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.1.0: the OAuth login page can be closed, and an e-mail code is asked after the password.
 *
 * The table of the e-mail codes is created (every statement of sql/install.php is idempotent).
 * The login page of an existing installation stays always open, as it was: nothing breaks for
 * the employees who connect Claude today. A new installation starts with it closed. The hook other
 * modules use to declare their own rights (actionMintyMcpServerRegisterRights) is declared too.
 */
function upgrade_module_1_1_0(MintyMcpServer $module): bool
{
    $queries = require __DIR__ . '/../sql/install.php';
    foreach ($queries as $query) {
        if (!Db::getInstance()->execute($query)) {
            (new ModuleLogger())->error('Upgrade 1.1.0 SQL failed: ' . Db::getInstance()->getMsgError());

            return false;
        }
    }

    if (!$module->createExtensionHook()) {
        (new ModuleLogger())->error('Upgrade 1.1.0: the extension hooks could not be declared.');

        return false;
    }

    if (false === Configuration::getGlobalValue(ModuleSettings::KEY_OAUTH_LOGIN_PAGE)) {
        return Configuration::updateGlobalValue(ModuleSettings::KEY_OAUTH_LOGIN_PAGE, LoginPageState::alwaysOpen()->toStored());
    }

    return true;
}
