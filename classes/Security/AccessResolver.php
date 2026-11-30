<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

use Mintfull\MintyMcpServer\Config\ModuleSettings;

/**
 * Effective rights = module settings (administrator) ∩ token scopes ∩ employee profile.
 * No layer can widen another one. Built-in and module rights go through the same checks.
 */
class AccessResolver
{
    public function __construct(
        private readonly ModuleSettings $settings,
        private readonly EmployeePermissionChecker $permissionChecker,
        private readonly ?RightCatalog $rights = null,
    ) {
    }

    /**
     * Rights an employee may put on a new token for a shop.
     *
     * @return list<RightInterface>
     */
    public function grantableCapabilities(\Employee $employee, int $idShop): array
    {
        return array_values(array_filter(
            $this->settings->allowedCapabilities($idShop),
            fn (RightInterface $capability): bool => $this->permissionChecker->isGranted($employee, $capability)
        ));
    }

    /**
     * @param list<RightInterface> $tokenScopes
     */
    public function resolve(array $tokenScopes, \Employee $employee, int $idShop): AccessReport
    {
        $allowedBySettings = RightCatalog::ids($this->settings->allowedCapabilities($idShop));
        $tokenValues = RightCatalog::ids($tokenScopes);

        $effective = [];
        $denials = [];
        foreach (($this->rights ?? RightCatalog::shared())->all() as $capability) {
            if (!in_array($capability->id(), $allowedBySettings, true)) {
                $denials[$capability->id()] = DenialReason::DISABLED_BY_ADMINISTRATOR;
            } elseif (!in_array($capability->id(), $tokenValues, true)) {
                $denials[$capability->id()] = DenialReason::NOT_GRANTED_TO_TOKEN;
            } elseif (!$this->permissionChecker->isGranted($employee, $capability)) {
                $denials[$capability->id()] = DenialReason::NOT_ALLOWED_BY_EMPLOYEE_PROFILE;
            } else {
                $effective[] = $capability;
            }
        }

        return new AccessReport($effective, $denials);
    }
}
