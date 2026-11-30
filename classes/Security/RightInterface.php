<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

/**
 * A right a token can carry: one PrestaShop back-office tab and one CRUD permission.
 *
 * Implemented by the built-in rights (the Capability enum) and by the rights other modules
 * declare (ExtensionRight). Code that only needs to check a right takes this interface,
 * so that a Capability case keeps working wherever it was accepted before.
 *
 * @api
 */
interface RightInterface
{
    /**
     * Stable identifier, also the OAuth scope: "products.read", "mymodule.reports.read".
     */
    public function id(): string;

    /**
     * Class name of the back-office tab whose permission the employee must hold (AdminProducts...).
     */
    public function tabClassName(): string;

    /**
     * @return 'read'|'create'|'update'|'delete'
     */
    public function permission(): string;

    /**
     * PrestaShop authorization role slug, as stored in ps_authorization_role.
     */
    public function psRole(): string;

    public function isWrite(): bool;

    /**
     * Shown with a "sensitive" badge: write rights and rights that reveal personal data.
     */
    public function isSensitive(): bool;

    /**
     * Group key used to sort rights on the settings, token and consent pages.
     */
    public function group(): string;

    /**
     * Human-readable label (English for built-in rights, translated in the back office).
     */
    public function label(): string;

    /**
     * Technical name of the module that declared the right, null for a built-in right.
     */
    public function module(): ?string;
}
