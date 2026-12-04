<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

if (!defined('_PS_VERSION_')) {
    exit;
}

// Skipped by PHP when PrestaShop already ran it in this upgrade (from 1.2.1 or before).
require_once __DIR__ . '/upgrade-1.2.2.php';

/**
 * 1.2.4, two steps, ChatGPT first so that it is done even when the repair fails.
 *
 * History repair: a shop that ran the early 1.2.1 build (no owner_ref) and whose upgrade to 1.2.2
 * failed still stores 1.2.2 or later, so upgrade-1.2.2.php never runs again there: history rows could
 * not be saved and the GDPR purge of a deleted customer found nothing. Replays the idempotent steps of
 * 1.2.1 and 1.2.2: owner_ref added, former_owner_ref added, history hooks (actionDeleteGDPRCustomer
 * included) registered, each only when missing. The history rows without an owner are given the current
 * customer of their object, on every shop: at worst the GDPR purge of that customer removes a few more
 * rows. A failure throws (see upgrade_module_1_2_2()): the module stays on at its previous version and
 * the next upgrade runs this script again.
 *
 * ChatGPT: it has its own box in Settings, off by default. A shop that allowed it before by typing
 * chatgpt.com in "Another application" would lose its ChatGPT connections, since chatgpt.com now follows
 * the ChatGPT rules only: this step ticks the box for it, and removes from "Another application" every
 * host that has its own box (claude.ai, claude.com, chatgpt.com), which the Settings now refuse.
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

    return upgrade_module_1_2_2($module);
}
