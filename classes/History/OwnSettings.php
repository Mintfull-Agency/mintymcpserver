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

    public static function contains(string $key): bool
    {
        return in_array(strtoupper($key), self::KEYS, true);
    }
}
