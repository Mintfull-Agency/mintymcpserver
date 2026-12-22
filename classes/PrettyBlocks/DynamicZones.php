<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

/**
 * Zones PrettyBlocks substitutes for a native content (product description, CMS page...).
 * The native content is a block of its own, which PrettyBlocks only adds to an EMPTY zone
 * on the first visit: a block written into an empty zone hides the native content.
 */
final class DynamicZones
{
    private const NATIVE_BLOCKS = [
        '~^product-description-\d+$~' => 'prettyblocks_product_description',
        '~^product-description-short-\d+$~' => 'prettyblocks_product_description_short',
        '~^category-description-\d+$~' => 'prettyblocks_category_description',
        '~^cms-description-\d+$~' => 'prettyblocks_cms_content',
    ];

    /**
     * Code of the block that renders the native content of the zone, null for an ordinary zone.
     */
    public static function nativeBlock(string $zone): ?string
    {
        foreach (self::NATIVE_BLOCKS as $pattern => $code) {
            if (1 === preg_match($pattern, $zone)) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Entity whose native content the zone replaces, null for an ordinary zone.
     *
     * @return array{variable: 'product'|'category'|'cms', id: int}|null variable: the Smarty variable its native block reads
     */
    public static function entity(string $zone): ?array
    {
        if (null === self::nativeBlock($zone) || 1 !== preg_match('~^(product|category|cms)-.*-(\d+)$~', $zone, $matches)) {
            return null;
        }

        return ['variable' => $matches[1], 'id' => (int) $matches[2]];
    }
}
