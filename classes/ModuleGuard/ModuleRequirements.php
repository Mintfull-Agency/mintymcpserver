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
     * productcomments, through ProductComment\ProductCommentRepository (reads, and writes when the
     * module offers no class to make them) and ProductCommentGateway (the module's own classes).
     *
     * Tested range: 5.0.3 (PrestaShop 8.1.0) to 9.0.0 (9.2.0). The install SQL of the versions in
     * between that PrestaShop ships (6.0.2, 7.0.0 and 8.0.1) creates the same columns.
     */
    public static function productComments(): ModuleRequirement
    {
        return new ModuleRequirement(
            'productcomments',
            'Product reviews',
            '5.0.3',
            '9.0.0',
            [
                'product_comment' => [
                    'id_product_comment', 'id_product', 'id_customer', 'id_guest', 'title', 'content',
                    'customer_name', 'grade', 'validate', 'deleted', 'date_add',
                ],
                'product_comment_grade' => ['id_product_comment', 'id_product_comment_criterion', 'grade'],
                'product_comment_report' => ['id_product_comment', 'id_customer'],
                'product_comment_usefulness' => ['id_product_comment', 'usefulness'],
                'product_comment_criterion_lang' => ['id_product_comment_criterion', 'id_lang', 'name'],
            ],
            'product_comment*'
        );
    }

    /**
     * @return list<ModuleRequirement>
     */
    public static function all(): array
    {
        return [self::mainMenu(), self::prettyBlocks(), self::productComments()];
    }
}
