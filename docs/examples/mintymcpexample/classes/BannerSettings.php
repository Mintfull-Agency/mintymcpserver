<?php

declare(strict_types=1);

namespace MintyMcpExample;

/**
 * The banner message, one per shop (ps_configuration).
 */
class BannerSettings
{
    public const KEY = 'MINTYMCPEXAMPLE_BANNER';
    public const MAX_LENGTH = 255;

    public function get(int $idShop): string
    {
        return (string) \Configuration::get(self::KEY, null, null, $idShop);
    }

    public function save(int $idShop, string $message): bool
    {
        return \Configuration::updateValue(self::KEY, $message, false, null, $idShop);
    }

    public static function uninstall(): bool
    {
        return \Configuration::deleteByName(self::KEY);
    }
}
