<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Shipping;

/**
 * When an edit of a carrier creates a new version of it, as the back office of each PrestaShop
 * version does.
 *
 * PrestaShop keeps the carrier of past orders as it was: an edit may copy the carrier to a new
 * row with the same id_reference (new id_carrier), and mark the old row deleted = 1. Orders,
 * carts and invoices keep the old id_carrier; product restrictions (product_carrier), cart rule
 * restrictions (cart_rule_carrier) and payment restrictions (module_carrier) are stored by
 * id_reference and follow the new version.
 *
 * - PrestaShop 8.x, and 9.x with the "carrier" feature flag off (legacy pages
 *   AdminCarrierWizardController / AdminCarriersController): every save of the carrier form
 *   copies the carrier, orders or not (RULE_ALWAYS).
 * - PrestaShop 9.x with the migrated carrier page (flag "carrier" on, the default from 9.0.0):
 *   EditCarrierCommand, SetCarrierRangesCommand and SetCarrierTaxRuleGroupCommand go through
 *   CarrierRepository::getEditableOrNewVersion(), which copies the carrier only when orders use it
 *   (order_carrier), and updates it in place otherwise (RULE_WHEN_USED).
 * - On every version, the toggles of the carrier list (enabled, free shipping) update the row in
 *   place (ObjectModel::toggleStatus(), processIsFree / ToggleCarrierIsFreeCommand): an edit that
 *   only switches one of them never copies.
 */
final class CarrierVersioning
{
    public const RULE_ALWAYS = 'every_edit';
    public const RULE_WHEN_USED = 'when_used_by_orders';

    /** Settings switched in place from the carrier list, one at a time. */
    private const LIST_TOGGLES = ['active', 'is_free'];

    public static function rule(string $psVersion, bool $migratedCarrierPage): string
    {
        return version_compare($psVersion, '9.0.0', '>=') && $migratedCarrierPage ? self::RULE_WHEN_USED : self::RULE_ALWAYS;
    }

    /**
     * @param list<string> $changedKeys CarrierState::SETTINGS that the edit changes
     * @param int $orders orders placed with this id_carrier
     */
    public static function copies(string $rule, array $changedKeys, int $orders): bool
    {
        if ([] === $changedKeys || self::isListToggle($changedKeys)) {
            return false;
        }

        return self::RULE_ALWAYS === $rule || $orders > 0;
    }

    /**
     * @param list<string> $changedKeys
     */
    public static function isListToggle(array $changedKeys): bool
    {
        return 1 === count($changedKeys) && in_array($changedKeys[0], self::LIST_TOGGLES, true);
    }

    /**
     * What the rule of this shop is, in words, for the answers.
     */
    public static function explain(string $rule): string
    {
        return self::RULE_ALWAYS === $rule
            ? 'On this shop, PrestaShop copies a carrier to a new id_carrier at every edit of its settings or costs (carrier page of PrestaShop 8, or of PrestaShop 9 with the migrated page off), as the back office does.'
            : 'On this shop (PrestaShop 9 carrier page), an edit of the settings or costs copies the carrier to a new id_carrier only when orders were placed with it; otherwise it is updated in place.';
    }
}
