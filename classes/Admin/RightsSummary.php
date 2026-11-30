<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Admin;

use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * Short reading of a set of rights for the back-office lists: the name of the ready-made set it
 * matches exactly, otherwise one line per group with the kinds of permission it covers
 * ("Orders: view, edit"). The full list stays available for the details.
 */
final class RightsSummary
{
    private const PERMISSIONS = ['read', 'create', 'update', 'delete'];

    /**
     * @param list<RightInterface> $catalog every known right, in display order (gives the group order)
     * @param array<string, list<RightInterface>> $presets ready-made sets by key
     * @param array<string, string> $presetLabels translated name of each ready-made set
     * @param array<string, string> $groupLabels translated label of each group key
     * @param array<string, string> $permissionLabels translated word for read, create, update and delete
     */
    public function __construct(
        private readonly array $catalog,
        private readonly array $presets,
        private readonly array $presetLabels,
        private readonly array $groupLabels,
        private readonly array $permissionLabels,
    ) {
    }

    /**
     * @param list<RightInterface> $rights
     *
     * @return array{preset: ?string, groups: list<array{label: string, permissions: list<string>}>, count: int}
     */
    public function summarize(array $rights): array
    {
        return [
            'preset' => $this->matchingPreset($rights),
            'groups' => $this->groups($rights),
            'count' => count(self::ids($rights)),
        ];
    }

    /**
     * Name of the ready-made set holding exactly these rights, null when none does.
     *
     * @param list<RightInterface> $rights
     */
    public function matchingPreset(array $rights): ?string
    {
        $ids = self::ids($rights);
        if ([] === $ids) {
            return null;
        }
        foreach ($this->presets as $key => $preset) {
            if (isset($this->presetLabels[$key]) && self::ids($preset) === $ids) {
                return $this->presetLabels[$key];
            }
        }

        return null;
    }

    /**
     * @param list<RightInterface> $rights
     *
     * @return list<array{label: string, permissions: list<string>}>
     */
    private function groups(array $rights): array
    {
        $order = [];
        foreach ($this->catalog as $right) {
            $order[$right->group()] ??= count($order);
        }

        $permissions = [];
        foreach ($rights as $right) {
            $permissions[$right->group()][$right->permission()] = true;
        }
        uksort($permissions, static fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));

        $groups = [];
        foreach ($permissions as $group => $kinds) {
            $words = [];
            foreach (self::PERMISSIONS as $permission) {
                if (isset($kinds[$permission])) {
                    $words[] = $this->permissionLabels[$permission] ?? $permission;
                }
            }
            $groups[] = ['label' => $this->groupLabels[$group] ?? $group, 'permissions' => $words];
        }

        return $groups;
    }

    /**
     * @param array<RightInterface> $rights
     *
     * @return list<string> sorted and de-duplicated identifiers
     */
    private static function ids(array $rights): array
    {
        $ids = array_values(array_unique(array_map(static fn (RightInterface $right): string => $right->id(), $rights)));
        sort($ids);

        return $ids;
    }
}
