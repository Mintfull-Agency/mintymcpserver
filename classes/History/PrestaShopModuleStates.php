<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleImpact;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleSwitcher;

/**
 * ModuleStates on the classes of module_set_active: same reads, same switcher, same rules.
 */
final class PrestaShopModuleStates implements ModuleStates
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly ModuleSwitcher $switcher,
        private readonly ModuleLogger $logger,
    ) {
    }

    public function enabledShops(string $name): ?array
    {
        $module = $this->modules->find($name, 0);

        return null === $module ? null : $this->modules->shopsWhereEnabled($module['id']);
    }

    public function disablingImpact(string $name): array
    {
        return ModuleImpact::ofDisabling($name, $this->modules->paymentModules(), $this->modules->carrierModules());
    }

    public function overrides(string $name): array
    {
        return $this->switcher->overrides($name);
    }

    public function mayManage(string $name, array $shopIds, int $idEmployee): bool
    {
        $module = $this->modules->find($name, 0);
        $employee = new \Employee($idEmployee);
        if (null === $module || !\Validate::isLoadedObject($employee)
            || !$this->switcher->mayView($module['id'], $employee)
            || !$this->switcher->mayConfigure($module['id'], $employee)
        ) {
            return false;
        }
        try {
            ShopAuthority::assertManagesAll($shopIds, $employee, 'module');
        } catch (ForbiddenException) {
            // The answer of the rule, not a failure: the preview names the reason.
            return false;
        }

        return true;
    }

    public function switch(string $name, bool $active, array $shopIds): void
    {
        $this->switcher->switch($name, $active, $shopIds);
        $this->logger->info(sprintf('Module %s %s on shops %s by an undo', $name, $active ? 'enabled' : 'disabled', implode(',', $shopIds)), [
            'module' => $name,
        ]);
    }
}
