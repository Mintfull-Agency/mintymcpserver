<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

// Skipped by PHP when PrestaShop already ran it in this upgrade.
require_once __DIR__ . '/upgrade-1.2.2.php';

/**
 * 1.2.3: repairs a shop that ran the early 1.2.1 build (no owner_ref) and whose upgrade to 1.2.2
 * failed: PrestaShop still stored 1.2.2, so upgrade-1.2.2.php never runs again there. History rows
 * could not be saved and the GDPR purge of a deleted customer found nothing.
 *
 * Replays the idempotent steps of 1.2.1 and 1.2.2: owner_ref added and filled in for the rows
 * already kept, former_owner_ref added, history hooks (actionDeleteGDPRCustomer included)
 * registered. Nothing changes on a shop that already has them.
 */
function upgrade_module_1_2_3(MintyMcpServer $module): bool
{
    return upgrade_module_1_2_2($module);
}
