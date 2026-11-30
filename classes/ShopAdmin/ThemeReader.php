<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Db;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use PrestaShop\PrestaShop\Core\Addon\Theme\Theme;
use PrestaShop\PrestaShop\Core\Addon\Theme\ThemeManagerBuilder;

/**
 * The theme of a shop as Design > Theme & Logo shows it: the theme in use, its parent, and the
 * page layouts of "Choose layouts". The theme is loaded through the core ThemeRepository for the
 * shop (its own config/themes/<theme>/shop<id>.json), as the back office does.
 */
class ThemeReader
{
    public function __construct(private readonly Db $db)
    {
    }

    /**
     * @return array{name: string, display_name: string, version: string, author: string, parent: string|null,
     *     default_layout: string, available_layouts: array<string, array{name: string, description: string}>, page_layouts: array<string, string>}
     */
    public function read(int $idShop): array
    {
        $theme = $this->load($idShop);
        $layouts = [];
        foreach ((array) $theme->getAvailableLayouts() as $key => $layout) {
            $layouts[(string) $key] = [
                'name' => is_array($layout) ? (string) ($layout['name'] ?? $key) : (string) $key,
                'description' => is_array($layout) ? (string) ($layout['description'] ?? '') : '',
            ];
        }
        $pageLayouts = [];
        foreach ((array) $theme->getPageLayouts() as $page => $layout) {
            if (is_scalar($layout) && '' !== (string) $layout) {
                $pageLayouts[(string) $page] = (string) $layout;
            }
        }
        $parent = $theme->get('parent');

        return [
            'name' => (string) $theme->getName(),
            'display_name' => (string) $theme->get('display_name', $theme->getName()),
            'version' => (string) $theme->get('version', ''),
            'author' => (string) $theme->get('author.name', ''),
            'parent' => is_string($parent) && '' !== $parent ? $parent : null,
            'default_layout' => (string) $theme->get('theme_settings.default_layout', ''),
            'available_layouts' => $layouts,
            'page_layouts' => $pageLayouts,
        ];
    }

    /**
     * Rows of "Choose layouts": every meta page with its title and description in the language.
     *
     * @return list<array{page: string, title: string, description: string}>
     */
    public function pages(int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT m.page, ml.title, ml.description FROM `' . _DB_PREFIX_ . 'meta` m'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'meta_lang` ml ON ml.id_meta = m.id_meta AND ml.id_lang = ' . $idLang . ' AND ml.id_shop = ' . $idShop
            . ' ORDER BY m.id_meta'
        );

        return array_map(static fn (array $row): array => [
            'page' => (string) $row['page'],
            'title' => (string) ($row['title'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
        ], is_array($rows) ? $rows : []);
    }

    /**
     * Folders of the themes present on the server.
     *
     * @return list<string>
     */
    public function installedThemes(): array
    {
        $themes = [];
        foreach (scandir(_PS_ALL_THEMES_DIR_) ?: [] as $entry) {
            if ('.' !== $entry[0] && is_file(_PS_ALL_THEMES_DIR_ . $entry . '/config/theme.yml')) {
                $themes[] = $entry;
            }
        }

        return $themes;
    }

    /**
     * The theme of the shop, as the core repository loads it for that shop.
     */
    public function load(int $idShop): Theme
    {
        $name = (string) $this->db->getValue('SELECT theme_name FROM `' . _DB_PREFIX_ . 'shop` WHERE id_shop = ' . $idShop, false);
        if ('' === $name || !is_dir(_PS_ALL_THEMES_DIR_ . $name)) {
            throw new NotFoundException(
                sprintf('The theme "%s" of this shop is missing from the server.', $name),
                'Check Design > Theme & Logo in the back office.'
            );
        }

        // The repository of the token's shop, whatever shop the request URL points to.
        $shop = new \Shop($idShop);
        $context = \Context::getContext()->cloneContext();
        $context->shop = $shop;

        return (new ThemeManagerBuilder($context, $this->db))->buildRepository($shop)->getInstanceByName($name);
    }
}
