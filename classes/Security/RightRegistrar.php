<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

/**
 * Received as $params['rights'] in the actionMintyMcpServerRegisterRights hook.
 *
 * It is bound to the module PrestaShop is running at that moment, so a module can only
 * declare rights under its own name, never redefine a built-in right or another module's.
 *
 * @api
 */
final class RightRegistrar
{
    public function __construct(
        private readonly RightCatalog $catalog,
        private readonly string $module,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the right does not start with "<your module>." or already exists
     */
    public function register(ExtensionRight $right): void
    {
        $this->catalog->register($right, $this->module);
    }

    /**
     * Technical name of the module the registrar is bound to.
     */
    public function module(): string
    {
        return $this->module;
    }
}
