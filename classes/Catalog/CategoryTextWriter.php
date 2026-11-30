<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Category;
use Configuration;
use Db;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Support\ScriptUrl;
use Tools;
use Validate;

/**
 * Reads and writes the texts of a product category (name, descriptions, SEO), language by
 * language, on one shop: category texts are stored per shop, the other shops keep theirs.
 */
class CategoryTextWriter
{
    /**
     * Texts of the given categories in the given languages, by category id. Categories not on
     * the shop, and the absolute root (no parent), are left out.
     *
     * @param list<int> $categoryIds
     * @param list<int> $langIds
     *
     * "missing" lists the languages the category has no texts row in yet: writing one of them
     * creates the row, and the core then requires its name and URL.
     *
     * @return array<int, array{parent_id: int, active: bool, texts: array<int, array<string, string>>, missing: list<int>}>
     */
    public function texts(int $idShop, array $langIds, array $categoryIds): array
    {
        if ([] === $categoryIds || [] === $langIds) {
            return [];
        }
        $ids = implode(',', array_map('intval', $categoryIds));
        $db = Db::getInstance();
        $categories = $db->executeS(
            'SELECT c.id_category, c.id_parent, c.active FROM `' . _DB_PREFIX_ . 'category` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'category_shop` cs ON cs.id_category = c.id_category AND cs.id_shop = ' . $idShop
            . ' WHERE c.id_category IN (' . $ids . ') AND c.id_parent > 0'
        ) ?: [];

        $empty = array_fill_keys(array_map([CategoryTexts::class, 'fieldName'], CategoryTexts::columnNames()), '');
        $texts = [];
        foreach ($categories as $row) {
            $texts[(int) $row['id_category']] = [
                'parent_id' => (int) $row['id_parent'],
                'active' => (bool) $row['active'],
                'texts' => array_fill_keys($langIds, $empty),
                'missing' => array_values(array_map('intval', $langIds)),
            ];
        }
        if ([] === $texts) {
            return [];
        }

        $columns = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', CategoryTexts::columnNames()));
        $rows = $db->executeS(
            'SELECT id_category, id_lang, ' . $columns . ' FROM `' . _DB_PREFIX_ . 'category_lang`'
            . ' WHERE id_shop = ' . $idShop
            . ' AND id_lang IN (' . implode(',', array_map('intval', $langIds)) . ')'
            . ' AND id_category IN (' . implode(',', array_keys($texts)) . ')'
        ) ?: [];
        foreach ($rows as $row) {
            $idCategory = (int) $row['id_category'];
            $texts[$idCategory]['missing'] = array_values(array_diff($texts[$idCategory]['missing'], [(int) $row['id_lang']]));
            foreach (CategoryTexts::columnNames() as $column) {
                $texts[(int) $row['id_category']]['texts'][(int) $row['id_lang']][CategoryTexts::fieldName($column)] = (string) ($row[$column] ?? '');
            }
        }

        return $texts;
    }

    /**
     * The other shops that have each category: they keep their own texts.
     *
     * @param list<int> $categoryIds
     *
     * @return array<int, list<int>> shop ids by category id
     */
    public function otherShops(int $idShop, array $categoryIds): array
    {
        if ([] === $categoryIds) {
            return [];
        }
        $rows = Db::getInstance()->executeS(
            'SELECT id_category, id_shop FROM `' . _DB_PREFIX_ . 'category_shop`'
            . ' WHERE id_category IN (' . implode(',', array_map('intval', $categoryIds)) . ') AND id_shop != ' . $idShop
            . ' ORDER BY id_shop'
        ) ?: [];
        $shops = [];
        foreach ($rows as $row) {
            $shops[(int) $row['id_category']][] = (int) $row['id_shop'];
        }

        return $shops;
    }

    /**
     * The columns checked against the shop's settings and the HTML purified, as they will be
     * stored: called on every entry before anything is written, so that a refused text never
     * stops a batch half-way.
     *
     * @param array<string, string> $columns value by column
     *
     * @return array<string, string>
     */
    public function prepare(int $idShop, array $columns): array
    {
        // Same rule as the core: accented letters only when the shop allows them in URLs.
        if (isset($columns['link_rewrite']) && !Validate::isLinkRewrite($columns['link_rewrite'])) {
            throw new InvalidArgumentsException('link_rewrite: letters, digits, dashes and underscores only, no space, e.g. "face-care".');
        }
        foreach (CategoryTexts::HTML_COLUMNS as $column) {
            if (!isset($columns[$column])) {
                continue;
            }
            $columns[$column] = (string) Tools::purifyHTML($columns[$column]);
            // Same rule as the core's field validation: iframes when the shop allows them.
            if (!Validate::isCleanHtml($columns[$column], (bool) Configuration::get('PS_ALLOW_HTML_IFRAME', null, null, $idShop))
                || ScriptUrl::htmlHasScriptUrl($columns[$column])
            ) {
                throw new InvalidArgumentsException(sprintf('%s: no <script>, <iframe>, <embed>, on...= attributes or javascript: links.', CategoryTexts::fieldName($column)));
            }
        }

        return $columns;
    }

    /**
     * Writes the given columns of one language on one shop, and nothing else.
     *
     * @param array<string, string> $columns value by column, in one language, already prepared
     */
    public function update(int $idShop, int $idCategory, int $idLang, array $columns): void
    {
        // Loaded in the one language written: the core would otherwise save every language, and
        // fill the empty required texts of the others with the default language's.
        $category = new Category($idCategory, $idLang, $idShop);
        if (!Validate::isLoadedObject($category)) {
            throw new NotFoundException(sprintf('No category %d on this shop.', $idCategory));
        }
        foreach ($columns as $column => $value) {
            $category->{$column} = $value;
        }
        // Only the given texts are saved (and checked). A language the category has no texts
        // in yet gets a full row: its name and URL are then required.
        $hasRow = (bool) Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'category_lang`'
            . ' WHERE id_category = ' . $idCategory . ' AND id_lang = ' . $idLang . ' AND id_shop = ' . $idShop
        );
        $toUpdate = [];
        foreach ($hasRow ? array_keys($columns) : CategoryTexts::columnNames() as $column) {
            $toUpdate[$column] = [$idLang => true];
        }
        $category->setFieldsToUpdate($toUpdate);
        // Only this list decides which shop's texts are written.
        $category->id_shop_list = [$idShop];
        // A text change moves nothing: without this, a sibling sharing the category's position
        // (common after a migration) makes update() renumber the siblings and rebuild the tree.
        $category->doNotRegenerateNTree = true;

        // A PrestaShopException (field validation, SQL, a module's hook) goes up as is: the tool
        // logs its message and tells the agent which categories were already written.
        if (!$category->update()) {
            throw new ToolException(sprintf('Category %d could not be saved.', $idCategory));
        }
    }
}
