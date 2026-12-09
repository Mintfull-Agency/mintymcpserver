<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Configuration keys the module's own tools write (main menu, translation guidelines). The
 * classes that write them take their key from here, so the history needs no knowledge of them.
 *
 * Their values are shown in the undo previews. Any other configuration key was written during
 * the call by PrestaShop or by another module (from a hook of the tool's write), maybe a
 * credential spelled outside the denylist of ChangeRecording: its value is hidden, and still
 * put back by an undo.
 */
final class OwnSettings
{
    public const MAIN_MENU_ITEMS = 'MOD_BLOCKTOPMENU_ITEMS';
    public const TRANSLATION_STYLE = 'MINTYMCPSERVER_TRANSLATION_STYLE';
    public const TRANSLATION_GLOSSARY = 'MINTYMCPSERVER_TRANSLATION_GLOSSARY';
    public const TRANSLATION_KEEP = 'MINTYMCPSERVER_TRANSLATION_KEEP';

    private const KEYS = [
        self::MAIN_MENU_ITEMS,
        self::TRANSLATION_STYLE,
        self::TRANSLATION_GLOSSARY,
        self::TRANSLATION_KEEP,
    ];

    // ---- Shipping preferences ----
    /**
     * PrestaShop keys that shipping_preferences_update writes itself (Shipping\ShippingPreferences
     * takes its keys from here): not the module's own, but plain shop settings, so their values are
     * shown in the undo previews as well. Only these: any other core key stays hidden.
     */
    public const SHIPPING_FREE_PRICE = 'PS_SHIPPING_FREE_PRICE';
    public const SHIPPING_FREE_WEIGHT = 'PS_SHIPPING_FREE_WEIGHT';
    public const SHIPPING_HANDLING = 'PS_SHIPPING_HANDLING';
    public const CARRIER_DEFAULT = 'PS_CARRIER_DEFAULT';
    public const CARRIER_DEFAULT_SORT = 'PS_CARRIER_DEFAULT_SORT';
    public const CARRIER_DEFAULT_ORDER = 'PS_CARRIER_DEFAULT_ORDER';

    private const SHIPPING_KEYS = [
        self::SHIPPING_FREE_PRICE,
        self::SHIPPING_FREE_WEIGHT,
        self::SHIPPING_HANDLING,
        self::CARRIER_DEFAULT,
        self::CARRIER_DEFAULT_SORT,
        self::CARRIER_DEFAULT_ORDER,
    ];
    // ---- end of shipping preferences ----

    public static function contains(string $key): bool
    {
        return in_array(strtoupper($key), self::KEYS, true);
    }

    /**
     * Whether the undo previews show the value of this key: the module's own settings and the
     * shipping preferences its tools write.
     */
    public static function isShown(string $key): bool
    {
        return self::contains($key) || in_array(strtoupper($key), self::SHIPPING_KEYS, true);
    }
}
