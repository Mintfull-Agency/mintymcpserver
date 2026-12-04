<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * 1.2.4: ChatGPT has its own box in Settings, off by default. A shop that allowed it before by typing
 * chatgpt.com in "Another application" would lose its ChatGPT connections, since chatgpt.com now follows
 * the ChatGPT rules only: this script ticks the box for it, and removes from "Another application" every
 * host that has its own box (claude.ai, claude.com, chatgpt.com), which the Settings now refuse.
 *
 * Idempotent. A failure is logged and never blocks the upgrade: the super administrator can tick the box
 * and clean the list in the Settings.
 */
function upgrade_module_1_2_4(MintyMcpServer $module): bool
{
    $logger = new ModuleLogger();
    try {
        $moved = (new ModuleSettings())->moveNamedApplicationsOutOfExtraHosts();
        if ([] !== $moved) {
            $logger->warning('Upgrade 1.2.4: ' . implode(', ', $moved) . ' removed from "Another application", these applications have their own box in Settings (ChatGPT ticked if chatgpt.com was listed).');
        }
    } catch (Exception $e) {
        $logger->error('Upgrade 1.2.4: the applications allowed to connect could not be updated (' . $e->getMessage() . '). Tick ChatGPT and remove chatgpt.com from "Another application" in Settings (Advanced Parameters > MCP for Claude).');
    }

    return true;
}
