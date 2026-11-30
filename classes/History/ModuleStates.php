<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * What the history needs to undo a module switch: where a module runs, what disabling it costs,
 * and the switch itself. Kept behind an interface so the revert rules are unit tested.
 */
interface ModuleStates
{
    /**
     * Shops where the module is enabled, or null when it is no longer installed.
     *
     * @return list<int>|null
     */
    public function enabledShops(string $name): ?array;

    /**
     * What the storefront loses when the module is disabled (payment, carrier, critical module),
     * empty when nothing known is at stake: module_set_active then needs acknowledge_impact.
     *
     * @return list<string>
     */
    public function disablingImpact(string $name): array;

    /**
     * Core classes the module overrides: only the back office can install them, and removing them
     * touches every shop.
     *
     * @return list<string>
     */
    public function overrides(string $name): array;

    /**
     * Whether the employee may switch the module on these shops: view and configure rights on the
     * module, and the shops in the employee account, as module_set_active checks.
     *
     * @param list<int> $shopIds
     */
    public function mayManage(string $name, array $shopIds, int $idEmployee): bool;

    /**
     * Enables or disables the module on these shops, as module_set_active does.
     *
     * @param list<int> $shopIds
     */
    public function switch(string $name, bool $active, array $shopIds): void;
}
