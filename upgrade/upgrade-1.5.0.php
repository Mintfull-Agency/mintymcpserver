<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.5.0: orders_export_documents, and the hook actionMintyMcpServerOrderDocuments through which other
 * modules add their files to an order export. The hook is declared here (createExtensionHook leaves the
 * hooks already declared alone). A failure is logged and never blocks the upgrade: PrestaShop creates
 * the hook anyway when a module registers on it.
 */
function upgrade_module_1_5_0(MintyMcpServer $module): bool
{
    if (!$module->createExtensionHook()) {
        (new ModuleLogger())->error('Upgrade 1.5.0: the hook actionMintyMcpServerOrderDocuments could not be declared; modules can still register on it.');
    }

    return true;
}
