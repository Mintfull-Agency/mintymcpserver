<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

/**
 * Core features that depend on the PrestaShop version the module runs on (8.1 to 9.x).
 *
 * Checked on the core itself (classes, properties) rather than on _PS_VERSION_, so that patched
 * or backported cores answer for what they really have.
 */
final class CoreFeatures
{
    /** @var array<string, bool> */
    private static array $cache = [];

    /**
     * Predefined feature values have a position (feature_value.position) from PrestaShop 9.0.
     */
    public static function featureValuePositions(): bool
    {
        return self::$cache[__FUNCTION__] ??= property_exists(\FeatureValue::class, 'position');
    }

    /**
     * The Symfony Merchandise Returns page e-mails the customer on a status change from PrestaShop 9.2
     * (the 9.0 and 9.1 command handler saves the status only).
     */
    public static function returnStatusHandlerSendsEmail(): bool
    {
        return self::$cache[__FUNCTION__] ??= method_exists(
            'PrestaShop\PrestaShop\Adapter\OrderReturn\CommandHandler\UpdateOrderReturnStateHandler',
            'sendStateChangeEmail'
        );
    }

    /**
     * Combination::delete() with a partial id_shop_list only takes the combination out of those shops
     * from PrestaShop 8.1: before, it also deleted its supplier references and cart lines on every
     * shop, and the stock of the context shop instead of the shops given. Marked by
     * ObjectModel::getShopIdsList(), added by the same change (it is what delete() reads since).
     */
    public static function combinationLeavesShopsAlone(): bool
    {
        // Always true on the cores PHPStan analyses (8.1+): false only in the PrestaShop 1.7.8 build.
        // @phpstan-ignore function.alreadyNarrowedType
        return self::$cache[__FUNCTION__] ??= method_exists(\ObjectModel::class, 'getShopIdsList');
    }

    /**
     * Lines of a merchandise return can be marked cancelled (order_return_detail.cancelled) from PrestaShop 9.2.
     */
    public static function returnLinesCancellable(): bool
    {
        return self::$cache[__FUNCTION__] ??= method_exists(\OrderReturn::class, 'setCancelledStatus');
    }
}
