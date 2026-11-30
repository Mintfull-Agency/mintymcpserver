<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ModuleStates;

/**
 * Installed modules and the shops they run on, switched as ModuleSwitcher does: the states
 * before and after are reported to the running recording.
 */
final class FakeModuleStates implements ModuleStates
{
    /** @var array<string, list<int>> shops where each installed module runs */
    public array $enabled = [];

    /** @var array<string, int> */
    public array $ids = [];

    /** @var array<string, list<string>> */
    public array $impact = [];

    /** @var array<string, list<string>> */
    public array $overrides = [];

    public bool $employeeMayManage = true;

    /** @var list<array{0: string, 1: bool, 2: list<int>}> */
    public array $switches = [];

    public function enabledShops(string $name): ?array
    {
        return $this->enabled[$name] ?? null;
    }

    public function disablingImpact(string $name): array
    {
        return $this->impact[$name] ?? [];
    }

    public function overrides(string $name): array
    {
        return $this->overrides[$name] ?? [];
    }

    public function mayManage(string $name, array $shopIds, int $idEmployee): bool
    {
        return $this->employeeMayManage;
    }

    public function switch(string $name, bool $active, array $shopIds): void
    {
        $this->switches[] = [$name, $active, $shopIds];
        $recording = ChangeCapture::active();
        $recording?->moduleWillSwitch($name, $this->ids[$name] ?? 0, $this->enabled[$name] ?? []);
        $shops = $this->enabled[$name] ?? [];
        $shops = $active ? array_merge($shops, $shopIds) : array_diff($shops, $shopIds);
        $shops = array_values(array_unique(array_map('intval', $shops)));
        sort($shops);
        $this->enabled[$name] = $shops;
        $recording?->moduleSwitched($name, $shops);
    }
}
