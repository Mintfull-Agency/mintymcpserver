<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ModuleGuard;

/**
 * The third-party modules whose tables the tools read or write, declared in one place.
 *
 * To update a tested range: check the tools against the new version of the module (its install
 * SQL and upgrade scripts for the tables below), then raise $maxTestedVersion. A version outside
 * the range never blocks a tool on its own: it only adds a warning while the tables and columns
 * below are present. When a tool starts using a new table or column, add it here in the same change.
 */
final class ModuleRequirements
{
    /**
     * ps_mainmenu, through ShopAdmin\MenuRepository and MenuWriter. The item list itself lives in
     * the core configuration table (MOD_BLOCKTOPMENU_ITEMS) and needs no declaration.
     *
     * Tested range: the versions shipped with PrestaShop 1.7.8.11 and 8.1.0 (2.3.2), 8.2.9 and 9.0.0
     * (2.3.4) and 9.2.0 (2.3.6), core versions of the CI. It starts at 2.3.0, shipped with 1.7.8.0: its
     * tables have the same columns as those of 2.3.2.
     */
    public static function mainMenu(): ModuleRequirement
    {
        return new ModuleRequirement(
            'ps_mainmenu',
            'Main menu',
            '2.3.0',
            '2.3.6',
            [
                'linksmenutop' => ['id_linksmenutop', 'id_shop', 'new_window'],
                'linksmenutop_lang' => ['id_linksmenutop', 'id_lang', 'id_shop', 'label', 'link'],
            ],
            'menu_*'
        );
    }

    /**
     * PrettyBlocks, through PrettyBlocks\BlockRepository and RevisionStore (the revision table is
     * this module's own and needs no declaration).
     *
     * Tested range: the versions the PrettyBlocks tools were written and checked against (3.2.0 and
     * 3.2.1, whose prettyblocks table is the same).
     *
     * Not guarded: pb_search_link_target, which only searches core tables (products, categories,
     * CMS pages, brands) for a link to put in a block.
     */
    public static function prettyBlocks(): ModuleRequirement
    {
        return new ModuleRequirement(
            'prettyblocks',
            'PrettyBlocks',
            '3.2.0',
            '3.2.1',
            [
                'prettyblocks' => [
                    'id_prettyblocks', 'instance_id', 'code', 'name', 'zone_name', 'position', 'template',
                    'default_params', 'config', 'state', 'id_shop', 'id_lang', 'date_add', 'date_upd',
                ],
            ],
            'pb_*',
            ['pb_search_link_target']
        );
    }

    /**
     * @return list<ModuleRequirement>
     */
    public static function all(): array
    {
        return [self::mainMenu(), self::prettyBlocks()];
    }
}
