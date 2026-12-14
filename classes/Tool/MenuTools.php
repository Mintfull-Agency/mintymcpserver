<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\ShopAdmin\MenuItems;
use Mintfull\MintyMcpServer\ShopAdmin\MenuLinkText;
use Mintfull\MintyMcpServer\ShopAdmin\MenuRepository;
use Mintfull\MintyMcpServer\ShopAdmin\MenuWriter;
use Mintfull\MintyMcpServer\ShopAdmin\ShopDirectory;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * The main menu of the storefront (module ps_mainmenu) of the token's shop: read it, add an item,
 * change a custom link. The menu and the custom links are per shop.
 */
final class MenuTools implements ToolProviderInterface, PromptProviderInterface
{
    private const NOT_AVAILABLE = 'The main menu module (ps_mainmenu) is not installed or not enabled on this shop: its theme may build the menu another way. '
        . 'When the module Minty Menu is installed, its mintymenu_* tools read and change the menus (with a compact tool list, '
        . 'shop_search_tools with "menu" finds them).';
    private const LIST_TOOLS = [
        'category' => 'categories_list',
        'product' => 'products_search',
        'cms_page' => 'cms_list',
        'cms_category' => 'cms_list',
        'brand' => 'manufacturers_list',
        'supplier' => 'the back office (Catalog > Brands & Suppliers)',
        'shop' => 'shop_get_context',
        'link' => 'menu_list (custom_links)',
    ];

    public function __construct(
        private readonly MenuRepository $menu,
        private readonly MenuWriter $writer,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $shops = new ShopDirectory($db);

        return new self(new MenuRepository($db, $shops), new MenuWriter($db, $shops, $logger), new LanguageResolver(), $logger);
    }

    public function getPrompts(): array
    {
        return [
            new PromptDefinition(
                'shop_storefront_menu',
                'Menu: storefront menu and page layouts',
                'Read and change the main menu of the storefront and the page layouts of the theme.',
                [],
                [Capability::MENU_READ],
                static fn (array $arguments, AuthContext $ctx): string => "Help me with the main menu of the storefront.\n\n"
                    . "RULES\n"
                    . "- Read the menu first with menu_list (and the theme with theme_get for page layouts, when that tool is available).\n"
                    . "- If menu_list answers available false, look for the mintymenu_* tools (module Minty Menu) before saying the menu cannot be changed.\n"
                    . "- Take category and page ids from categories_list and cms_list, never guess them.\n"
                    . "- One change per call; run menu_add_item and theme_set_page_layout with dry_run true first and wait for my go.\n"
                    . "- Custom links point to https:// addresses or to paths of the shop starting with /.\n"
            ),
        ];
    }

    public function getTools(): array
    {
        $types = array_keys(MenuItems::PREFIXES);
        $linkText = ' A string (the language of "language", or the default one), or an object keyed by language ISO code. 128 characters at most.';

        return [
            new ToolDefinition(
                'menu_list',
                'Menu: read the main menu',
                'Items of the storefront main menu of this shop (module ps_mainmenu), in menu order: categories, CMS pages and categories, products, '
                . 'brands, suppliers, shops and custom links, with their label; and every custom link of the shop, in the menu or not. '
                . 'On the storefront a category item shows the category and its sub-categories. Answers available false when ps_mainmenu does not run here; '
                . 'a shop that builds its menus with Minty Menu uses the mintymenu_* tools instead.',
                ['language' => Schema::language()],
                [],
                Capability::MENU_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listMenu($args, $ctx)
            ),
            new ToolDefinition(
                'menu_add_item',
                'Menu: add an item to the main menu',
                'Add one item to the main menu of this shop, at the end or at a position: a category, CMS page or category, product, brand, supplier, '
                . 'all brands / all suppliers, an existing custom link (id), or a new custom link (type link without id, with label and url). '
                . 'Take ids from the list tools (categories_list, cms_list...). Items cannot be removed through MCP yet: run it first with dry_run true '
                . '(the default), show the user the resulting menu and wait for their go.',
                [
                    'type' => Schema::enum($types, 'Kind of item.'),
                    'id' => Schema::id('Id of the category, page, product, brand, supplier, shop or custom link. Omit it for all_brands, all_suppliers and a new custom link.'),
                    'label' => Schema::translatable('New custom link only: text of the item; languages left out get the default language text.' . $linkText),
                    'url' => Schema::translatable('New custom link only: https:// address or path of the shop starting with /.' . $linkText),
                    'new_window' => Schema::boolean('New custom link only: open it in a new tab (default false).'),
                    'position' => Schema::integer('1-based place in the menu; at the end when omitted.', 1),
                    'language' => Schema::language(),
                    'dry_run' => Schema::boolean('true (default): report only, nothing changes.'),
                ],
                ['type'],
                Capability::MENU_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->addItem($args, $ctx),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'menu_update_link',
                'Menu: change a custom link',
                'Change the label, URL or "new tab" setting of a custom link of the main menu of this shop (ids from custom_links of menu_list). '
                . 'Only what is given changes; its place in the menu does not. Show the user the new texts and wait for their go before calling.',
                [
                    'link_id' => Schema::id('Custom link id, from custom_links of menu_list.'),
                    'label' => Schema::translatable('New label.' . $linkText),
                    'url' => Schema::translatable('New https:// address or path of the shop starting with /.' . $linkText),
                    'new_window' => Schema::boolean('Open the link in a new tab.'),
                    'language' => Schema::language(),
                ],
                ['link_id'],
                Capability::MENU_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateLink($args, $ctx),
                readOnly: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listMenu(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->languageId($args, $ctx);
        $language = $this->languages->isoCode($idLang, $ctx->idShop);
        if (!$this->menu->isAvailable($ctx->idShop)) {
            return ['available' => false, 'reason' => self::NOT_AVAILABLE, 'entries' => [], 'custom_links' => [], 'language' => $language];
        }
        $codes = $this->menu->itemCodes($ctx->idShop);
        $links = $this->menu->customLinks($ctx->idShop);

        return ['available' => true] + $this->entries($codes, $links, $ctx->idShop, $idLang)
            + ['custom_links' => $this->describeLinks($links, $codes, $ctx->idShop, $idLang), 'language' => $language];
    }

    /**
     * @return array<string, mixed>
     */
    private function addItem(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $type = $args->requireEnum('type', array_keys(MenuItems::PREFIXES));
        $id = $args->int('id', null, 1);
        $position = $args->int('position', null, 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $idLang = $this->languageId($args, $ctx);
        $this->assertAvailable($idShop);

        $newLink = 'link' === $type && null === $id;
        if (!$newLink && ($args->has('label') || $args->has('url') || $args->has('new_window'))) {
            throw new InvalidArgumentsException(
                'label, url and new_window only go with a new custom link (type link without id).',
                'To change an existing custom link, use menu_update_link.'
            );
        }
        $texts = [];
        if ($newLink) {
            $texts = $this->newLinkTexts($args, $idShop);
        } elseif (in_array($type, MenuItems::WITHOUT_ID, true)) {
            $id = 0;
        } elseif (null === $id) {
            throw new InvalidArgumentsException(sprintf('Argument "id" is required with type %s.', $type), sprintf('Find it with %s.', self::LIST_TOOLS[$type]));
        } elseif (!$this->itemExists($type, $id, $idShop)) {
            throw new NotFoundException(sprintf('No %s %d on this shop.', str_replace('_', ' ', $type), $id), sprintf('Find it with %s.', self::LIST_TOOLS[$type]));
        }

        $codes = $this->menu->itemCodes($idShop);
        $layout = $this->layout($codes, $this->menu->customLinks($idShop), $idShop, $idLang);
        $code = $newLink ? 'LNK0' : MenuItems::code($type, (int) $id);
        if (!$newLink && in_array($code, $codes, true)) {
            $shown = array_search($code, array_column($layout['entries'], 'code'), true);
            throw new ConflictException(
                false === $shown
                    ? sprintf('This item is already in the menu settings (%s) but the storefront does not show it: its object is missing or not on this shop.', $code)
                    : sprintf('This item is already in the menu (%s, position %d).', $code, $shown + 1),
                'Read the menu with menu_list; nothing to add.'
            );
        }
        // Positions are those of menu_list, which leaves out the items the storefront skips.
        $visible = count($layout['entries']);
        if (null !== $position && ($position < 1 || $position > $visible + 1)) {
            throw new InvalidArgumentsException(
                sprintf('Argument "position" must be between 1 and %d.', $visible + 1),
                'Omit it to put the item at the end of the menu.'
            );
        }
        $storedPosition = null === $position || $position > $visible ? null : $layout['indexes'][$position - 1] + 1;
        $order = MenuItems::insert($codes, $code, $storedPosition);
        ShopAuthority::assertManagesAll([$idShop], $ctx->employee, 'menu');
        $report = [
            'type' => $type,
            'id' => $newLink ? null : $id,
            'position' => $position ?? $visible + 1,
            'creates_custom_link' => $newLink,
            'dry_run' => $dryRun,
        ];
        if ($newLink) {
            $report['texts'] = $this->textsByIso($texts, $idShop);
        }
        if ($dryRun) {
            return $report + ['note' => 'The item would be shown on this shop only, at once (the menu cache is cleared).'];
        }

        if ($newLink) {
            $id = $this->writer->addLink($idShop, (bool) $args->bool('new_window', false), $texts);
            $order = MenuItems::insert($codes, MenuItems::code('link', $id), $storedPosition);
            $report['id'] = $id;
        }
        try {
            $this->writer->saveItems($idShop, $order);
        } catch (\RuntimeException $e) {
            if (!$newLink) {
                throw $e;
            }
            $this->logger->error(sprintf('Main menu: custom link %d created but the item list was not saved: %s', (int) $id, $e->getMessage()), ['id_shop' => $idShop]);
            throw new ConflictException(
                sprintf('The custom link %d was created, but the menu could not be saved: it is not in the menu yet.', (int) $id),
                sprintf('Call menu_add_item again with type link and id %d (no label or url).', (int) $id)
            );
        }
        $this->writer->clearMenuCache();
        $this->logger->info(sprintf('Main menu: %s %d added at position %d', $type, (int) $id, $report['position']), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
        ]);
        $links = $this->menu->customLinks($idShop);

        return ['added' => true] + $report + $this->entries($this->menu->itemCodes($idShop), $links, $idShop, $idLang);
    }

    /**
     * @return array<string, mixed>
     */
    private function updateLink(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $linkId = $args->requireInt('link_id', 1);
        $newWindow = $args->bool('new_window');
        $idLang = $this->languageId($args, $ctx);
        $this->assertAvailable($idShop);
        if (!$args->has('label') && !$args->has('url') && null === $newWindow) {
            throw new InvalidArgumentsException('Nothing to change: give label, url or new_window.');
        }
        $link = $this->menu->customLinks($idShop)[$linkId] ?? null;
        if (null === $link) {
            throw new NotFoundException(sprintf('No custom link %d on this shop.', $linkId), 'Find it in custom_links of menu_list.');
        }
        if (0 === $link['id_shop']) {
            throw new ConflictException(
                sprintf('The custom link %d is shared by every shop: changing it here would change it everywhere.', $linkId),
                'Edit it in the back office (Modules > Main menu > Configure), from the "All shops" context.'
            );
        }
        ShopAuthority::assertManagesAll([$idShop], $ctx->employee, 'menu link');

        $labels = $this->texts($args, 'label', $idShop, $idLang);
        $urls = $this->texts($args, 'url', $idShop, $idLang);
        $defaultLang = $this->defaultLanguage($idShop);
        $changes = [];
        $texts = [];
        foreach (array_unique(array_merge(array_keys($labels), array_keys($urls))) as $lang) {
            $current = $link['texts'][$lang] ?? null;
            $iso = $this->languages->isoCode($lang, $idShop);
            $text = [
                'label' => $labels[$lang] ?? $current['label'] ?? $link['texts'][$defaultLang]['label'] ?? null,
                'url' => $urls[$lang] ?? $current['url'] ?? $link['texts'][$defaultLang]['url'] ?? null,
            ];
            if (null === $text['label'] || null === $text['url']) {
                throw new InvalidArgumentsException(
                    sprintf('The link has no text in "%s" yet: give both label and url for it.', $iso),
                    'Call again with label and url as objects keyed by language.'
                );
            }
            foreach (['label', 'url'] as $field) {
                if ($text[$field] !== ($current[$field] ?? null)) {
                    $changes[] = ['field' => $field, 'language' => $iso, 'old' => $current[$field] ?? null, 'new' => $text[$field]];
                }
            }
            $texts[$lang] = $text;
        }
        if (null !== $newWindow && $newWindow !== $link['new_window']) {
            $changes[] = ['field' => 'new_window', 'language' => null, 'old' => $link['new_window'], 'new' => $newWindow];
        }
        if ([] === $changes) {
            return ['changed' => false, 'link_id' => $linkId, 'reason' => 'The link already has these values.'];
        }

        $this->writer->updateLink($linkId, $idShop, $newWindow, $texts, array_keys($link['texts']));
        $this->writer->clearMenuCache();
        $this->logger->info(sprintf('Main menu: custom link %d changed (%s)', $linkId, implode(', ', array_unique(array_column($changes, 'field')))), [
            'id_shop' => $idShop,
            'id_employee' => (int) $ctx->employee->id,
        ]);
        $links = $this->menu->customLinks($idShop);
        $after = $this->describeLinks(array_intersect_key($links, [$linkId => true]), $this->menu->itemCodes($idShop), $idShop, $idLang);

        return ['changed' => true, 'link_id' => $linkId, 'changes' => $changes, 'link' => $after[0] ?? null];
    }

    /**
     * Texts of a new custom link for every language of the shop; a language left out takes the
     * default language text.
     *
     * @return array<int, array{label: string, url: string}>
     */
    private function newLinkTexts(Args $args, int $idShop): array
    {
        if (!$args->has('label') || !$args->has('url')) {
            throw new InvalidArgumentsException('A new custom link needs a label and a url.', 'Give both, or an id to add an existing custom link.');
        }
        $defaultLang = $this->defaultLanguage($idShop);
        $labels = $this->texts($args, 'label', $idShop, $defaultLang, true);
        $urls = $this->texts($args, 'url', $idShop, $defaultLang, true);
        if (!isset($labels[$defaultLang], $urls[$defaultLang])) {
            throw new InvalidArgumentsException(
                sprintf('Give the label and url in the default language of the shop (%s).', $this->languages->isoCode($defaultLang, $idShop)),
                'The other languages take that text when left out.'
            );
        }
        $texts = [];
        foreach ($this->languages->languageIds($idShop) as $lang) {
            $texts[$lang] = ['label' => $labels[$lang] ?? $labels[$defaultLang], 'url' => $urls[$lang] ?? $urls[$defaultLang]];
        }

        return $texts;
    }

    /**
     * A label or url argument, by language id, each value checked.
     *
     * @return array<int, string>
     */
    private function texts(Args $args, string $field, int $idShop, int $idLang, bool $stringFillsAll = false): array
    {
        if (!$args->has($field)) {
            return [];
        }
        $values = $this->languages->toLangValues($args->raw($field), $field, $idShop, $idLang, $stringFillsAll, MenuLinkText::MAX_LENGTH);
        foreach ($values as $lang => $value) {
            $values[$lang] = 'url' === $field ? MenuLinkText::url($value, $field) : MenuLinkText::label($value, $field);
        }

        return $values;
    }

    /**
     * The menu items in order, with what they point to, and the codes whose object is gone.
     *
     * @param list<string> $codes
     * @param array<int, array{id: int, id_shop: int, new_window: bool, texts: array<int, array{label: string, url: string}>}> $links
     *
     * @return array{entries: list<array<string, mixed>>, skipped: list<string>}
     */
    private function entries(array $codes, array $links, int $idShop, int $idLang): array
    {
        $layout = $this->layout($codes, $links, $idShop, $idLang);

        return ['entries' => $layout['entries'], 'skipped' => $layout['skipped']];
    }

    /**
     * The entries of the menu, plus the index in the stored codes of each entry.
     *
     * @param list<string> $codes
     * @param array<int, array{id: int, id_shop: int, new_window: bool, texts: array<int, array{label: string, url: string}>}> $links
     *
     * @return array{entries: list<array<string, mixed>>, skipped: list<string>, indexes: list<int>}
     */
    private function layout(array $codes, array $links, int $idShop, int $idLang): array
    {
        $parsed = array_map([MenuItems::class, 'parse'], $codes);
        $ids = [];
        foreach ($parsed as $item) {
            if (null !== $item['type']) {
                $ids[$item['type']][] = $item['id'];
            }
        }
        $names = [];
        foreach ($ids as $type => $list) {
            $names[$type] = 'link' === $type ? [] : $this->menu->names($type, $list, $idShop, $idLang);
        }
        $defaultLang = $this->defaultLanguage($idShop);
        $entries = [];
        $skipped = [];
        $indexes = [];
        foreach ($parsed as $index => $item) {
            $type = $item['type'];
            $entry = ['position' => count($entries) + 1, 'code' => $codes[$index], 'type' => $type, 'id' => $item['id']];
            if ('link' === $type && isset($links[$item['id']])) {
                $text = self::linkText($links[$item['id']], $idLang, $defaultLang);
                $entries[] = $entry + $text + ['new_window' => $links[$item['id']]['new_window']];
            } elseif ('all_brands' === $type || 'all_suppliers' === $type) {
                $entries[] = array_merge($entry, ['id' => null, 'label' => 'all_brands' === $type ? 'All brands' : 'All suppliers']);
            } elseif (null !== $type && isset($names[$type][$item['id']])) {
                $entries[] = $entry + ['label' => $names[$type][$item['id']]];
            } else {
                $skipped[] = $codes[$index];

                continue;
            }
            $indexes[] = $index;
        }

        return ['entries' => $entries, 'skipped' => $skipped, 'indexes' => $indexes];
    }

    /**
     * @param array<int, array{id: int, id_shop: int, new_window: bool, texts: array<int, array{label: string, url: string}>}> $links
     * @param list<string> $codes
     *
     * @return list<array<string, mixed>>
     */
    private function describeLinks(array $links, array $codes, int $idShop, int $idLang): array
    {
        $defaultLang = $this->defaultLanguage($idShop);
        $rows = [];
        foreach ($links as $link) {
            $rows[] = ['link_id' => $link['id']] + self::linkText($link, $idLang, $defaultLang) + [
                'new_window' => $link['new_window'],
                'in_menu' => in_array(MenuItems::code('link', $link['id']), $codes, true),
                'translated' => '' !== ($link['texts'][$idLang]['label'] ?? ''),
                'shared_by_all_shops' => 0 === $link['id_shop'],
            ];
        }

        return $rows;
    }

    /**
     * The label and URL the storefront shows: the language's, or the default language's when empty.
     *
     * @param array{id: int, id_shop: int, new_window: bool, texts: array<int, array{label: string, url: string}>} $link
     *
     * @return array{label: string, url: string}
     */
    private static function linkText(array $link, int $idLang, int $defaultLang): array
    {
        $text = $link['texts'][$idLang] ?? null;
        if (null === $text || '' === $text['label']) {
            $text = $link['texts'][$defaultLang] ?? ['label' => '', 'url' => ''];
        }

        return ['label' => $text['label'], 'url' => $text['url']];
    }

    /**
     * @param array<int, array{label: string, url: string}> $texts
     *
     * @return array<string, array{label: string, url: string}>
     */
    private function textsByIso(array $texts, int $idShop): array
    {
        $result = [];
        foreach ($texts as $lang => $text) {
            $result[$this->languages->isoCode($lang, $idShop)] = $text;
        }

        return $result;
    }

    private function itemExists(string $type, int $id, int $idShop): bool
    {
        return 'link' === $type ? isset($this->menu->customLinks($idShop)[$id]) : $this->menu->exists($type, $id, $idShop);
    }

    private function assertAvailable(int $idShop): void
    {
        if (!$this->menu->isAvailable($idShop)) {
            throw new ConflictException(self::NOT_AVAILABLE, 'Install or enable ps_mainmenu in the back office first, or edit the menu where the theme defines it.');
        }
    }

    private function defaultLanguage(int $idShop): int
    {
        return (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
    }

    private function languageId(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
    }
}
