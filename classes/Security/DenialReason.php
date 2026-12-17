<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

use Mintfull\MintyMcpServer\Admin\TabPath;

/**
 * Why a capability is not effective for a given call. Shown to the AI client
 * so the user understands which layer is blocking.
 */
enum DenialReason: string
{
    case DISABLED_BY_ADMINISTRATOR = 'disabled_by_administrator';
    case NOT_GRANTED_TO_TOKEN = 'not_granted_to_token';
    case NOT_ALLOWED_BY_EMPLOYEE_PROFILE = 'not_allowed_by_employee_profile';

    /**
     * What the user must do to obtain the right, in back-office terms.
     */
    public function hint(RightInterface $capability): string
    {
        return match ($this) {
            self::DISABLED_BY_ADMINISTRATOR => sprintf(
                'Ask a super administrator to allow "%s" in ' . TabPath::SETTINGS . '.',
                $capability->label()
            ),
            self::NOT_GRANTED_TO_TOKEN => sprintf(
                'Create a new token with "%s" checked in ' . TabPath::ROOT . ' (Create a token), then replace the old one in the MCP client.',
                $capability->label()
            ),
            self::NOT_ALLOWED_BY_EMPLOYEE_PROFILE => $capability instanceof Capability && null !== $capability->permissionModule()
                ? sprintf(
                    'Ask an administrator to give your PrestaShop profile the "%s" permission on the %s module (Advanced Parameters > Team > Permissions, Modules).',
                    $capability->permissionLabel(),
                    $capability->permissionModule()
                )
                : sprintf(
                    'Ask an administrator to give your PrestaShop profile the "%s" permission on the %s page (Advanced Parameters > Team > Permissions).',
                    $capability->permission(),
                    $capability->tabClassName()
                ),
        };
    }

    public function explanation(): string
    {
        return match ($this) {
            self::DISABLED_BY_ADMINISTRATOR => 'This capability is disabled in the module settings of this shop.',
            self::NOT_GRANTED_TO_TOKEN => 'This token was not created with this capability.',
            self::NOT_ALLOWED_BY_EMPLOYEE_PROFILE => 'The PrestaShop profile of the employee owning this token does not have this permission.',
        };
    }
}
