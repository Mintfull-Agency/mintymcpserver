<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * The item codes ps_mainmenu stores in MOD_BLOCKTOPMENU_ITEMS ("CAT3,CMS_CAT1,LNK2"), in menu order.
 */
final class MenuItems
{
    /** Code prefix by type, as ps_mainmenu writes them. */
    public const PREFIXES = [
        'category' => 'CAT',
        'product' => 'PRD',
        'cms_page' => 'CMS',
        'cms_category' => 'CMS_CAT',
        'all_brands' => 'ALLMAN',
        'brand' => 'MAN',
        'all_suppliers' => 'ALLSUP',
        'supplier' => 'SUP',
        'link' => 'LNK',
        'shop' => 'SHOP',
    ];

    /** Types without an object: their code always ends with 0. */
    public const WITHOUT_ID = ['all_brands', 'all_suppliers'];

    /**
     * @return list<string>
     */
    public static function split(string $stored): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $stored)), static fn (string $code): bool => '' !== $code));
    }

    /**
     * @return array{type: string|null, id: int}
     */
    public static function parse(string $code): array
    {
        // Same pattern as the module: the longest uppercase prefix, then digits.
        if (1 !== preg_match('/^([A-Z_]*)([0-9]+)$/', $code, $match)) {
            return ['type' => null, 'id' => 0];
        }
        $type = array_search($match[1], self::PREFIXES, true);

        return ['type' => false === $type ? null : $type, 'id' => (int) $match[2]];
    }

    public static function code(string $type, int $id): string
    {
        if (!isset(self::PREFIXES[$type])) {
            throw new InvalidArgumentsException(sprintf('Unknown menu item type "%s".', $type));
        }

        return self::PREFIXES[$type] . (in_array($type, self::WITHOUT_ID, true) ? 0 : $id);
    }

    /**
     * Puts the code at a 1-based position, at the end when none is given.
     *
     * @param list<string> $codes
     *
     * @return list<string>
     */
    public static function insert(array $codes, string $code, ?int $position): array
    {
        $max = count($codes) + 1;
        if (null !== $position && ($position < 1 || $position > $max)) {
            throw new InvalidArgumentsException(
                sprintf('Argument "position" must be between 1 and %d.', $max),
                'Omit it to put the item at the end of the menu.'
            );
        }
        array_splice($codes, (null === $position ? $max : $position) - 1, 0, [$code]);

        return array_values($codes);
    }
}
