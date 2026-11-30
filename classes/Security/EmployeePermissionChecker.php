<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

/**
 * Asks PrestaShop itself whether an employee profile holds a permission.
 * Nothing is cached: a right removed in Advanced Parameters > Permissions
 * takes effect on the very next MCP call.
 */
class EmployeePermissionChecker
{
    public const MCP_TAB_ROLE = 'ROLE_MOD_TAB_ADMINMINTYMCPSERVER_READ';

    /** @var array<int, list<string>> role slugs per profile, for the current request only */
    private array $rolesByProfile = [];

    public function isGranted(\Employee $employee, RightInterface $capability): bool
    {
        if (!$employee->id || !$employee->active) {
            return false;
        }

        if ($employee->isSuperAdmin()) {
            return true;
        }

        return in_array($capability->psRole(), $this->roles((int) $employee->id_profile), true);
    }

    /**
     * One query per profile and request instead of one per capability.
     *
     * @return list<string>
     */
    private function roles(int $idProfile): array
    {
        if (!isset($this->rolesByProfile[$idProfile])) {
            $roles = \Access::getRoles($idProfile);
            $this->rolesByProfile[$idProfile] = is_array($roles) ? array_values(array_map('strval', $roles)) : [];
        }

        return $this->rolesByProfile[$idProfile];
    }

    /**
     * Access to the "MCP for Claude" page is the switch for MCP use: removing it from a profile
     * cuts the existing tokens of its employees too.
     */
    public function canUseMcp(\Employee $employee): bool
    {
        if (!$employee->id || !$employee->active) {
            return false;
        }

        return $employee->isSuperAdmin()
            || in_array(self::MCP_TAB_ROLE, $this->roles((int) $employee->id_profile), true);
    }

    public function canAccessShop(\Employee $employee, int $idShop): bool
    {
        return $employee->isSuperAdmin() || $employee->hasAuthOnShop($idShop);
    }
}
