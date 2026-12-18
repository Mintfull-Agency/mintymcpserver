<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\CustomerMessage\MailLayouts;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 2.2.0: thank-you and goodwill e-mails to customers (customer_message_send), and drafts of pb_preview.
 * - the tables mintymcpserver_customer_message, mintymcpserver_customer_message_optout and
 *   mintymcpserver_pb_preview are created (every statement of sql/install.php is idempotent);
 * - the hook actionListMailThemes adds the templates to the e-mail themes, and they are built with
 *   the theme in use for the languages that have none (the files shipped in mails/en and mails/fr
 *   stay: "Generate emails" in Design > Email Theme rebuilds them with the shop's theme).
 * The new right customer_messages.send is closed: an administrator opens it in Settings.
 * Connections and the other rights stay as they are.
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
    if (!$module->registerHook('actionListMailThemes')) {
        (new ModuleLogger())->error('Upgrade 2.2.0: the hook actionListMailThemes could not be registered.');

        return false;
    }
    MailLayouts::generate(new ModuleLogger());

    return true;
}
