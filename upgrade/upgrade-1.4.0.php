<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Names of the module tab before 1.4.0, and the names that replace them.
 */
const MINTYMCPSERVER_1_4_0_TAB_NAMES = [
    'MCP for Claude' => 'MCP server',
    'MCP pour Claude' => 'Serveur MCP',
];

/**
 * 1.4.0: the module speaks to any MCP client (Claude, ChatGPT, Codex...), so its tab "MCP for Claude"
 * becomes "MCP server" ("Serveur MCP" in French).
 *
 * Only the languages whose name is still an old default are renamed (exact, case-sensitive match): a
 * name a merchant changed in Advanced Parameters > Menus is left alone. The wording of the tab (the
 * source the back office translates) follows the same rule. Idempotent: once renamed, nothing matches.
 *
 * A failure is logged and never blocks the upgrade: the tab can be renamed by hand in Menus.
 */
function upgrade_module_1_4_0(MintyMcpServer $module): bool
{
    $db = Db::getInstance();
    $class = pSQL(MintyMcpServer::ADMIN_TAB);
    $queries = [];
    foreach (MINTYMCPSERVER_1_4_0_TAB_NAMES as $old => $new) {
        $queries[] = 'UPDATE `' . _DB_PREFIX_ . 'tab_lang` tl'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'tab` t ON (t.`id_tab` = tl.`id_tab`)'
            . " SET tl.`name` = '" . pSQL($new) . "'"
            . " WHERE t.`class_name` = '" . $class . "' AND BINARY tl.`name` = '" . pSQL($old) . "'";
    }
    $queries[] = 'UPDATE `' . _DB_PREFIX_ . 'tab`'
        . " SET `wording` = '" . pSQL(MINTYMCPSERVER_1_4_0_TAB_NAMES['MCP for Claude']) . "'"
        . " WHERE `class_name` = '" . $class . "' AND BINARY `wording` = 'MCP for Claude'";

    try {
        foreach ($queries as $sql) {
            if (!$db->execute($sql)) {
                throw new RuntimeException($db->getMsgError());
            }
        }
    } catch (Exception $e) {
        (new ModuleLogger())->error('Upgrade 1.4.0: the "MCP for Claude" tab could not be renamed (' . $e->getMessage() . '). Rename it "MCP server" in Advanced Parameters > Menus if needed.');
    }

    return true;
}
