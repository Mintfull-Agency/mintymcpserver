<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Cms;

/**
 * Compares a CMS category name with one already stored.
 */
final class CategoryName
{
    /**
     * The name as CMSCategory::add() stores it: "1. Help" becomes "01. Help".
     */
    public static function stored(string $name): string
    {
        return (string) preg_replace('/^([1-9]\.)/', '0$1', $name);
    }

    /**
     * Whether a new name is the stored one, case aside.
     */
    public static function same(string $stored, string $name): bool
    {
        return mb_strtolower($stored) === mb_strtolower(self::stored($name));
    }
}
