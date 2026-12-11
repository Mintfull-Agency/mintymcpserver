<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Cms\CategoryName;
use Mintfull\MintyMcpServer\Cms\CmsReader;
use Mintfull\MintyMcpServer\Cms\CmsTexts;
use Mintfull\MintyMcpServer\Cms\CmsWriter;
use Mintfull\MintyMcpServer\Cms\LinkBlockContent;
use Mintfull\MintyMcpServer\Cms\SiblingOrder;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * CMS pages and categories: list, create, edit, move and delete them on the shop of the token.
 *
 * A page or category can belong to several shops: its texts are per shop, its category,
 * position and status are shared. Every write that changes the shared columns is refused
 * without all_shops, and the employee must manage every shop it touches.
 */
final class CmsTools implements ToolProviderInterface
{
    private const KINDS = ['page', 'category'];
    private const SHARED_HELP = 'A page or category can belong to several shops: its texts are per shop, but its category, position and status are shared. '
        . 'A change to those on an item that other shops have is refused unless all_shops is true: tell the user which shops it touches first. '
        . 'It is also refused when your employee account cannot manage one of those shops.';
    private const CATEGORY_DESCRIPTION = 'Description, plain text: PrestaShop removes HTML tags from it, so text with tags is refused.';
    private const LINK_BLOCKS_NOTE = 'These footer link blocks (ps_linklist) are also shown on shops where the page stays, or on shops your account cannot manage, '
        . 'so the page was left in them: on this shop they show an empty link. Tell the user to fix them in Design > Link widget.';

    public function __construct(
        private readonly CmsReader $reader,
        private readonly CmsWriter $writer,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new CmsReader($db), new CmsWriter($db, $logger), new LanguageResolver(), $logger);
    }

    public function getTools(): array
    {
        $language = Schema::string('Language ISO code of the texts (e.g. "fr"). Defaults to the shop default language.');

        return [
            new ToolDefinition(
                'cms_list',
                'CMS: list pages and categories',
                'Tree of the CMS pages and categories of this shop, in their order: id, title, URL, status, and the other shops each one also belongs to. '
                . 'Category 1 is the CMS home: a page there sits in no category. ' . self::SHARED_HELP,
                ['language' => Schema::string('Language ISO code of the names (e.g. "fr"). Defaults to the shop default language.')],
                [],
                Capability::CMS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listCms($args, $ctx)
            ),
            new ToolDefinition(
                'cms_get_page',
                'CMS: read a page',
                'Texts of a CMS page of this shop in one language (title, SEO title, meta description, URL, HTML content), its category, status, '
                . 'the other shops it belongs to and the footer link blocks (ps_linklist) that list it.',
                ['page_id' => Schema::id('Page id (see cms_list).'), 'language' => $language],
                ['page_id'],
                Capability::CMS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getPage($args, $ctx)
            ),
            new ToolDefinition(
                'cms_create_page',
                'CMS: create a page',
                'Create a CMS page on this shop only, at the end of a category, with the same texts in every language: translate them afterwards with '
                . 'cms_update_page. It is created hidden unless active is true. Ask the user to confirm the title and the category first.',
                [
                    'title' => Schema::string('Title of the page (also its meta title).'),
                    'content' => Schema::string('HTML content.'),
                    'category_id' => Schema::id('CMS category; 1 = the CMS home (default).'),
                    'link_rewrite' => Schema::string('End of the URL, e.g. "delivery-and-returns". Made from the title when omitted.'),
                    'seo_title' => Schema::string('Title in search engines, when different.'),
                    'meta_description' => Schema::string('Meta description.'),
                    'active' => Schema::boolean('Visible on the shop (default false).'),
                    'indexation' => Schema::boolean('Listed for search engines (default true).'),
                ],
                ['title'],
                Capability::CMS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createPage($args, $ctx),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'cms_update_page',
                'CMS: edit a page',
                'Change the texts of a CMS page of this shop in one language (only the fields given), show or hide it, or list it for search engines. '
                . 'The texts change on this shop only. ' . self::SHARED_HELP . ' To change its category or its place, use cms_move.',
                [
                    'page_id' => Schema::id('Page id (see cms_list).'),
                    'fields' => self::pageFields(),
                    'language' => $language,
                    'active' => Schema::boolean('Show (true) or hide (false) the page.'),
                    'indexation' => Schema::boolean('List it for search engines.'),
                    'all_shops' => Schema::boolean('Allow a change of status on a page other shops have.'),
                ],
                ['page_id'],
                Capability::CMS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updatePage($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'cms_create_category',
                'CMS: create a category',
                'Create a CMS category on this shop only, at the end of its parent, with the same name in every language (translate it with cms_update_category). '
                . 'Does nothing if the parent already has a category of that name on this shop: its id is returned. '
                . 'Ask the user to confirm the name and the parent first.',
                [
                    'name' => Schema::string('Name of the category.'),
                    'parent_id' => Schema::id('Parent CMS category; 1 = the CMS home (default).'),
                    'description' => Schema::string(self::CATEGORY_DESCRIPTION),
                    'link_rewrite' => Schema::string('End of the URL. Made from the name when omitted.'),
                    'active' => Schema::boolean('Visible on the shop (default true).'),
                ],
                ['name'],
                Capability::CMS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createCategory($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'cms_update_category',
                'CMS: edit a category',
                'Rename a CMS category of this shop or change its other texts in one language (only the fields given), or show or hide it. '
                . 'The texts change on this shop only. ' . self::SHARED_HELP . ' To change its parent or its place, use cms_move.',
                [
                    'category_id' => Schema::id('Category id (see cms_list).'),
                    'fields' => self::categoryFields(),
                    'language' => $language,
                    'active' => Schema::boolean('Show (true) or hide (false) the category.'),
                    'all_shops' => Schema::boolean('Allow a change of status on a category other shops have.'),
                ],
                ['category_id'],
                Capability::CMS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateCategory($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'cms_move',
                'CMS: move a page or category',
                'Move a CMS page to another category, take it out to the CMS home (parent_id 1), or change its place among its siblings; '
                . 'the same for a category and its parent (its pages and sub-categories follow). ' . self::SHARED_HELP
                . ' The target category must be on every shop of the item.',
                [
                    'kind' => Schema::enum(self::KINDS, 'page or category.'),
                    'id' => Schema::id('Page or category id.'),
                    'parent_id' => Schema::id('Target category; 1 = the CMS home (takes a page out of its category). Omit it to reorder in place.'),
                    'position' => Schema::integer('1-based place among the pages (or sub-categories) of the target on this shop. Omit it to put it last.', 1),
                    'all_shops' => Schema::boolean('Allow the move of an item other shops have.'),
                ],
                ['kind', 'id'],
                Capability::CMS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->move($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'cms_delete',
                'CMS: delete a page or category',
                'Delete a CMS page or an empty CMS category of this shop. When other shops have it, it is only taken off this shop and stays there. '
                . 'A category with pages or sub-categories (on any shop) is refused: move or delete them first. '
                . 'Always run it first with dry_run true, show the user what will go (and the footer link blocks that list the page), and wait for their go. '
                . 'A deleted page cannot be restored: the result keeps its texts in this language. '
                . 'The terms of service page (Shop Parameters > Order settings) is refused. The page is removed from the footer link blocks '
                . '(ps_linklist) of this shop; blocks also shown on shops that keep it are listed in link_blocks_cleanup for the user to fix.',
                [
                    'kind' => Schema::enum(self::KINDS, 'page or category.'),
                    'id' => Schema::id('Page or category id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.', true),
                ],
                ['kind', 'id'],
                Capability::CMS_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->delete($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listCms(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idLang = $this->languageId($args, $ctx);

        $pageShops = $this->reader->otherShopsByItem('page', $idShop);
        $categoryShops = $this->reader->otherShopsByItem('category', $idShop);
        $pages = [];
        foreach ($this->reader->pages($idShop, $idLang) as $page) {
            $pages[$page['category']][] = $page + [
                'url' => $this->pageUrl($page['id'], $page['link_rewrite'], $idLang, $idShop),
                'other_shops' => $pageShops[$page['id']] ?? [],
            ];
        }
        $children = [];
        $categories = [];
        foreach ($this->reader->categories($idShop, $idLang) as $category) {
            $categories[$category['id']] = $category;
            $children[$category['parent']][] = $category['id'];
        }
        $reached = [];
        $tree = static function (int $id) use (&$tree, &$reached, $categories, $children, $pages, $categoryShops): array {
            $reached[$id] = true;

            return ($categories[$id] ?? ['id' => $id]) + [
                'other_shops' => CmsReader::ROOT === $id ? [] : $categoryShops[$id] ?? [],
                'pages' => $pages[$id] ?? [],
                'categories' => array_map($tree, $children[$id] ?? []),
            ];
        };
        $result = ['shops' => $this->reader->shopNames()] + $this->language($idLang, $idShop) + ['tree' => $tree(CmsReader::ROOT)];

        // Items of the shop whose parent category is not on it: the tree cannot reach them.
        $outside = [
            'categories' => array_values(array_diff_key($categories, $reached)),
            'pages' => array_merge(...array_values(array_diff_key($pages, $reached))),
        ];
        if ([] !== $outside['categories'] || [] !== $outside['pages']) {
            $result['outside_tree'] = $outside + ['note' => 'Their parent category is not on this shop: move them with cms_move to make them reachable.'];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function getPage(Args $args, AuthContext $ctx): array
    {
        $pageId = $args->requireInt('page_id', 1);
        $idLang = $this->languageId($args, $ctx);

        return $this->describePage($ctx->idShop, $pageId, $idLang) + ['link_blocks' => $this->reader->linkBlocks($pageId, $ctx->idShop)];
    }

    /**
     * @return array<string, mixed>
     */
    private function createPage(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $title = $args->requireString('title');
        $categoryId = (int) $args->int('category_id', CmsReader::ROOT, 1);
        $active = (bool) $args->bool('active', false);
        $indexation = (bool) $args->bool('indexation', true);

        $this->reader->item('category', $idShop, $categoryId);
        $texts = CmsTexts::page(self::nonEmpty([
            'title' => $title,
            'content' => (string) $args->string('content', ''),
            'link_rewrite' => (string) $args->string('link_rewrite', ''),
            'seo_title' => (string) $args->string('seo_title', ''),
            'meta_description' => (string) $args->string('meta_description', ''),
        ], 'title'), $this->accentedUrls($ctx));
        ShopAuthority::assertManagesAll([$idShop], $ctx->employee, 'CMS page');

        $created = $this->writer->createPage($idShop, $texts->columns, $categoryId, $active, $indexation);
        $idPage = $created['id'];
        $this->logger->info(sprintf('CMS page %d "%s" created in CMS category %d', $idPage, trim($title), $categoryId), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_cms' => $idPage,
            'id_cms_category' => $categoryId,
        ]);

        return ['created' => true] + self::warnings($created['warning']) + $this->describePage($idShop, $idPage, $ctx->idLang);
    }

    /**
     * @return array<string, mixed>
     */
    private function updatePage(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $pageId = $args->requireInt('page_id', 1);
        $idLang = $this->languageId($args, $ctx);
        $active = $args->bool('active');
        $indexation = $args->bool('indexation');
        $allShops = (bool) $args->bool('all_shops', false);

        $page = $this->reader->item('page', $idShop, $pageId);
        $texts = CmsTexts::page(self::fields($args), $this->accentedUrls($ctx));
        if ($texts->isEmpty() && null === $active && null === $indexation) {
            throw new InvalidArgumentsException('Nothing to change: give fields, active or indexation.');
        }
        if (null !== $active || null !== $indexation) {
            $this->guardShared('page', $pageId, $ctx, $allShops, 'its status');
        } else {
            ShopAuthority::assertManagesAll([$idShop], $ctx->employee, 'CMS page');
        }
        $before = $this->reader->texts('page', $idShop, $pageId, $idLang);
        $this->writer->updatePage($idShop, $pageId, $idLang, $texts->columns, $active, $indexation);
        $this->logger->info(sprintf('CMS page %d, language %d: %s', $pageId, $idLang, implode(', ', self::changedColumns($texts, $active, $indexation))), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_cms' => $pageId,
            'id_lang' => $idLang,
        ]);

        return [
            'updated' => true,
            'was_active' => $page['active'],
            'previous_texts' => array_intersect_key($before, $texts->columns),
            'notes' => self::urlNotes($texts, $before),
        ] + $this->describePage($idShop, $pageId, $idLang);
    }

    /**
     * @return array<string, mixed>
     */
    private function createCategory(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idLang = $ctx->idLang;
        $name = $args->requireString('name');
        $parentId = (int) $args->int('parent_id', CmsReader::ROOT, 1);
        $active = (bool) $args->bool('active', true);

        $this->reader->item('category', $idShop, $parentId);
        $texts = CmsTexts::category(self::nonEmpty([
            'name' => $name,
            'description' => (string) $args->string('description', ''),
            'link_rewrite' => (string) $args->string('link_rewrite', ''),
        ], 'name'), $this->accentedUrls($ctx));
        foreach ($this->reader->categories($idShop, $idLang) as $category) {
            if ($category['parent'] === $parentId && CategoryName::same($category['name'], $texts->columns['name'])) {
                return ['created' => false, 'category' => $category];
            }
        }
        ShopAuthority::assertManagesAll([$idShop], $ctx->employee, 'CMS category');

        $created = $this->writer->createCategory($idShop, $texts->columns, $parentId, $active);
        $idCategory = $created['id'];
        $this->logger->info(sprintf('CMS category %d "%s" created under %d', $idCategory, $texts->columns['name'], $parentId), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_cms_category' => $idCategory,
            'id_parent' => $parentId,
        ]);

        return ['created' => true, 'category' => ['id' => $idCategory, 'parent' => $parentId, 'name' => $texts->columns['name'], 'active' => $active]]
            + self::warnings($created['warning']);
    }

    /**
     * @return array<string, mixed>
     */
    private function updateCategory(Args $args, AuthContext $ctx): array
    {
        $categoryId = $args->requireInt('category_id', 1);
        if (CmsReader::ROOT === $categoryId) {
            throw new InvalidArgumentsException('The CMS home cannot be edited.', 'Pick another category in cms_list.');
        }
        $idShop = $ctx->idShop;
        $idLang = $this->languageId($args, $ctx);
        $active = $args->bool('active');
        $allShops = (bool) $args->bool('all_shops', false);

        $category = $this->reader->item('category', $idShop, $categoryId);
        $texts = CmsTexts::category(self::fields($args), $this->accentedUrls($ctx));
        if ($texts->isEmpty() && null === $active) {
            throw new InvalidArgumentsException('Nothing to change: give fields or active.');
        }
        if (null !== $active) {
            $this->guardShared('category', $categoryId, $ctx, $allShops, 'its status');
        } else {
            ShopAuthority::assertManagesAll([$idShop], $ctx->employee, 'CMS category');
        }
        $before = $this->reader->texts('category', $idShop, $categoryId, $idLang);
        $this->writer->updateCategory($idShop, $categoryId, $idLang, $texts->columns, $active);
        $this->logger->info(sprintf('CMS category %d, language %d: %s', $categoryId, $idLang, implode(', ', self::changedColumns($texts, $active, null))), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_cms_category' => $categoryId,
            'id_lang' => $idLang,
        ]);

        return [
            'updated' => true,
            'was_active' => $category['active'],
            'previous_texts' => array_intersect_key($before, $texts->columns),
            'texts' => $this->reader->texts('category', $idShop, $categoryId, $idLang),
            'other_shops' => $this->reader->otherShops('category', $categoryId, $idShop),
            'notes' => self::urlNotes($texts, $before),
        ] + $this->language($idLang, $idShop);
    }

    /**
     * @return array<string, mixed>
     */
    private function move(Args $args, AuthContext $ctx): array
    {
        $kind = $args->requireEnum('kind', self::KINDS);
        $id = $args->requireInt('id', 1);
        $parentId = $args->int('parent_id', null, 1);
        $position = $args->int('position', null, 1);
        $allShops = (bool) $args->bool('all_shops', false);
        if ('category' === $kind && CmsReader::ROOT === $id) {
            throw new InvalidArgumentsException('The CMS home cannot be moved.');
        }
        $idShop = $ctx->idShop;
        $item = $this->reader->item($kind, $idShop, $id);
        $target = $parentId ?? $item['parent'];
        $this->reader->item('category', $idShop, $target);
        if ('category' === $kind && in_array($id, $this->reader->ancestors($target), true)) {
            throw new InvalidArgumentsException('A category cannot go inside itself or one of its sub-categories.', 'Pick a parent_id outside of it.');
        }
        $others = $this->guardShared($kind, $id, $ctx, $allShops, 'its place');
        $missing = $this->reader->categoryMissingFrom($target, $others);
        if ([] !== $missing) {
            throw new InvalidArgumentsException(
                sprintf('The %s is also on shops %s, where category %d does not exist: pick another category.', $kind, implode(', ', $missing), $target),
                'Pick a target category present on every shop of the item.'
            );
        }

        $siblings = $this->reader->children($kind, $target);
        $order = SiblingOrder::place($siblings, $this->reader->onShop($kind, $siblings, $idShop), $id, $position);
        if ('page' === $kind) {
            $this->writer->movePage($idShop, $id, $item['parent'], $target, $order);
        } else {
            $this->writer->moveCategory($idShop, $id, $item['parent'], $target, $order);
        }
        $this->logger->info(sprintf('CMS %s %d moved from category %d to %d, position %s', $kind, $id, $item['parent'], $target, $position ?? 'last'), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
            'page' === $kind ? 'id_cms' : 'id_cms_category' => $id,
            'id_parent' => $target,
        ]);

        return [
            'moved' => true,
            'from' => $item['parent'],
            'to' => $target,
            'order_on_this_shop' => $this->reader->onShop($kind, $this->reader->children($kind, $target), $idShop),
            'other_shops' => $others,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function delete(Args $args, AuthContext $ctx): array
    {
        $kind = $args->requireEnum('kind', self::KINDS);
        $id = $args->requireInt('id', 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        if ('category' === $kind && CmsReader::ROOT === $id) {
            throw new InvalidArgumentsException('The CMS home cannot be deleted.');
        }
        $idShop = $ctx->idShop;
        $idLang = $ctx->idLang;
        $item = $this->reader->item($kind, $idShop, $id);
        if ('category' === $kind) {
            $pages = $this->reader->children('page', $id);
            $categories = $this->reader->children('category', $id);
            if ([] !== $pages || [] !== $categories) {
                throw new ConflictException(
                    sprintf('Category %d still holds %d pages and %d sub-categories (all shops): move or delete them first.', $id, count($pages), count($categories)),
                    'Move them with cms_move or delete them with cms_delete, then call again.'
                );
            }
        }
        // Shared or not, only this shop's rows go: the item stays on its other shops.
        ShopAuthority::assertManagesAll([$idShop], $ctx->employee, 'page' === $kind ? 'CMS page' : 'CMS category');
        $others = $this->reader->otherShops($kind, $id, $idShop);
        $linkBlocks = ['clean' => [], 'by_hand' => []];
        if ('page' === $kind) {
            $this->guardTermsOfService($id, $idShop, $others);
            $linkBlocks = $this->linkBlocksToClean($id, $ctx, $others);
        }
        $report = [
            'kind' => $kind,
            'id' => $id,
            'effect' => [] === $others ? 'deleted for good' : sprintf('taken off this shop only; it stays on shops %s', implode(', ', $others)),
            'texts' => $this->reader->texts($kind, $idShop, $id, $idLang),
            'parent' => $item['parent'],
            'link_blocks' => 'page' === $kind ? $this->reader->linkBlocks($id, $idShop) : [],
            'dry_run' => $dryRun,
        ] + $this->language($idLang, $idShop);
        if ($dryRun) {
            return $report + self::linkBlocksReport(array_keys($linkBlocks['clean']), $linkBlocks['by_hand'], true);
        }
        if ('page' === $kind) {
            $this->writer->deletePage($idShop, $id);
            $report += $this->cleanLinkBlocks($id, $idShop, $linkBlocks['clean'], $linkBlocks['by_hand']);
        } else {
            $this->writer->deleteCategory($idShop, $id);
        }
        $this->logger->info(sprintf('CMS %s %d %s', $kind, $id, $report['effect']), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
            'page' === $kind ? 'id_cms' : 'id_cms_category' => $id,
        ]);

        return $report + ['deleted' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function describePage(int $idShop, int $idPage, int $idLang): array
    {
        $page = $this->reader->item('page', $idShop, $idPage);
        $texts = $this->reader->texts('page', $idShop, $idPage, $idLang);

        return [
            'page' => [
                'id' => $idPage,
                'category' => $page['parent'],
                'active' => $page['active'],
                'indexation' => $page['indexation'] ?? false,
                'texts' => $texts,
                'url' => $this->pageUrl($idPage, $texts['link_rewrite'] ?? null, $idLang, $idShop),
                'other_shops' => $this->reader->otherShops('page', $idPage, $idShop),
            ],
        ] + $this->language($idLang, $idShop);
    }

    /**
     * Refuses to delete the page the checkout links to as terms of service, on the shops it leaves:
     * this one, or every shop when it is deleted for good.
     *
     * @param list<int> $others the other shops of the page, which keep it
     */
    private function guardTermsOfService(int $idPage, int $idShop, array $others): void
    {
        $shops = [] === $others ? array_values(array_unique(array_merge([$idShop], array_keys($this->reader->shopNames())))) : [$idShop];
        $terms = $this->reader->termsOfServiceShops($idPage, $shops);
        if ([] === $terms) {
            return;
        }
        $names = $this->reader->shopNames();
        throw new ConflictException(
            sprintf(
                'The page %d is the terms of service page of %s (Shop Parameters > Order settings > Terms of service): the checkout would link to a missing page.',
                $idPage,
                implode(', ', array_map(static fn (int $shop): string => ($names[$shop] ?? '#' . $shop) . ' (' . $shop . ')', $terms))
            ),
            'Ask the user to choose another terms of service page in Shop Parameters > Order settings first, then call again.'
        );
    }

    /**
     * The footer link blocks of this shop that list the page: those the page can be removed from
     * (shown only on shops that lose it, all managed by the employee) and those left to the user.
     *
     * @param list<int> $others the other shops of the page, which keep it
     *
     * @return array{clean: array<int, string>, by_hand: list<int>} new content by block id, and block ids
     */
    private function linkBlocksToClean(int $idPage, AuthContext $ctx, array $others): array
    {
        $clean = [];
        $byHand = [];
        foreach ($this->reader->linkBlocksListing($idPage) as $block) {
            if (!in_array($ctx->idShop, $block['shops'], true)) {
                continue;
            }
            $content = LinkBlockContent::withoutPage($block['content'], $idPage);
            if (null !== $content && [] === array_intersect($block['shops'], $others) && self::managesAll($block['shops'], $ctx->employee)) {
                $clean[$block['id']] = $content;
            } else {
                $byHand[] = $block['id'];
            }
        }

        return ['clean' => $clean, 'by_hand' => $byHand];
    }

    /**
     * Removes the deleted page from the link blocks; a failure there leaves them to the user.
     *
     * @param array<int, string> $clean new content by block id
     * @param list<int> $byHand
     *
     * @return array<string, mixed>
     */
    private function cleanLinkBlocks(int $idPage, int $idShop, array $clean, array $byHand): array
    {
        try {
            $this->writer->rewriteLinkBlocks($clean);
        } catch (\Throwable $e) {
            $this->logger->error('CMS page deleted, but it could not be removed from its footer link blocks: ' . $e->getMessage(), [
                'id_shop' => $idShop,
                'id_cms' => $idPage,
                'link_blocks' => implode(',', array_keys($clean)),
            ]);

            return self::linkBlocksReport([], array_merge(array_keys($clean), $byHand), false);
        }

        return self::linkBlocksReport(array_keys($clean), $byHand, false);
    }

    /**
     * @param list<int> $cleaned
     * @param list<int> $byHand
     *
     * @return array<string, mixed>
     */
    private static function linkBlocksReport(array $cleaned, array $byHand, bool $dryRun): array
    {
        if ([] === $cleaned && [] === $byHand) {
            return [];
        }
        $report = [$dryRun ? 'link_blocks_page_will_be_removed_from' : 'link_blocks_page_removed_from' => $cleaned];
        if ([] !== $byHand) {
            $report['link_blocks_to_fix'] = $byHand;
            $report['link_blocks_note'] = self::LINK_BLOCKS_NOTE;
        }

        return ['link_blocks_cleanup' => $report];
    }

    /**
     * Same rule as ShopAuthority::assertManagesAll(), as a test.
     *
     * @param list<int> $shopIds
     */
    private static function managesAll(array $shopIds, \Employee $employee): bool
    {
        if (!\Shop::isFeatureActive() || $employee->isSuperAdmin()) {
            return true;
        }
        foreach ($shopIds as $idShop) {
            if (!$employee->hasAuthOnShop($idShop)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function warnings(?string $warning): array
    {
        return null === $warning ? [] : ['warnings' => [$warning]];
    }

    private function accentedUrls(AuthContext $ctx): bool
    {
        return (bool) \Configuration::get('PS_ALLOW_ACCENTED_CHARS_URL', null, null, $ctx->idShop);
    }

    /**
     * Refuses a change of the shared columns of an item other shops have, unless all_shops,
     * and in any case when the employee cannot manage one of the shops it touches.
     *
     * @return list<int> the other shops of the item
     */
    private function guardShared(string $kind, int $id, AuthContext $ctx, bool $allShops, string $what): array
    {
        $others = $this->reader->otherShops($kind, $id, $ctx->idShop);
        ShopAuthority::assertManagesAll(array_merge([$ctx->idShop], $others), $ctx->employee, 'CMS ' . $kind);
        if ([] !== $others && !$allShops) {
            $names = $this->reader->shopNames();
            throw new ConflictException(
                sprintf(
                    'The %s %d is also on %s: changing %s changes it there too. Tell the user, then call again with all_shops true if they agree.',
                    $kind,
                    $id,
                    implode(', ', array_map(static fn (int $shop): string => ($names[$shop] ?? '#' . $shop) . ' (' . $shop . ')', $others)),
                    $what
                ),
                'Name the shops to the user and wait for their go before calling again with all_shops true.'
            );
        }

        return $others;
    }

    private function languageId(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
    }

    /**
     * @return array{language: string, id_lang: int}
     */
    private function language(int $idLang, int $idShop): array
    {
        return ['language' => $this->languages->isoCode($idLang, $idShop), 'id_lang' => $idLang];
    }

    private function pageUrl(int $idPage, ?string $linkRewrite, int $idLang, int $idShop): string
    {
        return (string) \Context::getContext()->link->getCMSLink($idPage, $linkRewrite, null, $idLang, $idShop);
    }

    /**
     * The "fields" argument: an object of texts.
     *
     * @return array<string, mixed>
     */
    private static function fields(Args $args): array
    {
        if (!$args->has('fields')) {
            return [];
        }
        $fields = $args->raw('fields');
        if (!is_array($fields) || ([] !== $fields && array_is_list($fields))) {
            throw new InvalidArgumentsException(
                'Argument "fields" must be an object of texts, e.g. {"title": "..."}.',
                null,
                ['fields' => 'must be an object']
            );
        }

        /** @var array<string, mixed> $fields */
        return $fields;
    }

    /**
     * Drops the optional texts left empty, so that they keep their default.
     *
     * @param array<string, string> $texts
     *
     * @return array<string, string>
     */
    public static function nonEmpty(array $texts, string $required): array
    {
        return array_filter(
            $texts,
            static fn (string $value, string $key): bool => $required === $key || '' !== trim($value),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * @return list<string>
     */
    private static function changedColumns(CmsTexts $texts, ?bool $active, ?bool $indexation): array
    {
        return array_merge(
            array_keys($texts->columns),
            null === $active ? [] : ['active ' . (int) $active],
            null === $indexation ? [] : ['indexation ' . (int) $indexation]
        );
    }

    /**
     * @param array<string, string> $before texts before the change
     *
     * @return list<string>
     */
    private static function urlNotes(CmsTexts $texts, array $before): array
    {
        if (!isset($texts->columns['link_rewrite']) || $texts->columns['link_rewrite'] === ($before['link_rewrite'] ?? '')) {
            return [];
        }

        return [sprintf('The URL changed: the old one (%s) no longer works. Suggest a redirection to the user.', $before['link_rewrite'] ?? '')];
    }

    /**
     * @return array<string, mixed>
     */
    private static function pageFields(): array
    {
        return [
            'type' => 'object',
            'description' => 'Texts of the page to change, in the given language. Only the fields given change.',
            'properties' => [
                'title' => Schema::string('Title of the page (also its meta title).'),
                'seo_title' => Schema::string('Title in search engines, when different.'),
                'meta_description' => Schema::string('Meta description.'),
                'link_rewrite' => Schema::string('End of the URL, e.g. "delivery-and-returns". Changing it breaks the old URL.'),
                'content' => Schema::string('HTML content.'),
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function categoryFields(): array
    {
        return [
            'type' => 'object',
            'description' => 'Texts of the category to change, in the given language. Only the fields given change.',
            'properties' => [
                'name' => Schema::string('Name of the category.'),
                'description' => Schema::string(self::CATEGORY_DESCRIPTION),
                'meta_title' => Schema::string('Title in search engines.'),
                'meta_description' => Schema::string('Meta description.'),
                'link_rewrite' => Schema::string('End of the URL. Changing it breaks the old URL.'),
            ],
            'additionalProperties' => false,
        ];
    }
}
