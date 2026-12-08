<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Shipping;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\ShopAdmin\ShopDirectory;

/**
 * The configuration values of the shipping preferences, at the scope the back office writes them:
 * the shop of the call when multistore is on, the global value otherwise
 * (Configuration::updateValue() resolves a shop scope to the global one in a single shop).
 */
class ShippingSettingsStore
{
    public const LEVEL_SHOP = 'shop';
    public const LEVEL_GROUP = 'shop_group';
    public const LEVEL_GLOBAL = 'global';

    public function __construct(private readonly ShopDirectory $shops)
    {
    }

    public function multistore(): bool
    {
        return \Shop::isFeatureActive();
    }

    /**
     * The value the shop uses (its own, else its group's, else the global one).
     */
    public function get(string $key, int $idShop): string
    {
        $value = \Configuration::get($key, null, $this->shops->groupOf($idShop), $idShop);

        return false === $value || null === $value ? '' : (string) $value;
    }

    /**
     * Where the value the shop uses is defined.
     */
    public function level(string $key, int $idShop): string
    {
        if (!$this->multistore()) {
            return self::LEVEL_GLOBAL;
        }
        $idGroup = $this->shops->groupOf($idShop);
        if (\Configuration::hasKey($key, null, null, $idShop)) {
            return self::LEVEL_SHOP;
        }
        if (\Configuration::hasKey($key, null, $idGroup)) {
            return self::LEVEL_GROUP;
        }

        return self::LEVEL_GLOBAL;
    }

    /**
     * Writes the value for the shop (multistore) or for every shop (single shop), reported to the
     * history by hand: PrestaShop before 9.1.0 runs no hook on configuration writes.
     */
    public function set(string $key, string $value, int $idShop): void
    {
        $idGroup = $this->shops->groupOf($idShop);
        ChangeCapture::active()?->configurationWillChange($key, false, $idGroup, $idShop);
        if (!\Configuration::updateValue($key, $value, false, $idGroup, $idShop)) {
            throw new \RuntimeException(sprintf('The setting %s could not be saved.', $key));
        }
    }

    public function weightUnit(): string
    {
        return (string) \Configuration::get('PS_WEIGHT_UNIT');
    }

    public function currency(): string
    {
        return (string) \Currency::getIsoCodeById((int) \Configuration::get('PS_CURRENCY_DEFAULT'));
    }
}
