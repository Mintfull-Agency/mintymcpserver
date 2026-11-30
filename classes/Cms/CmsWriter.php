<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Cms;

use CMS;
use CMSCategory;
use Configuration;
use Db;
use Hook;
use Language;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Support\ScriptUrl;
use ObjectModel;
use Tools;
use Validate;

/**
 * Writes CMS pages and categories. Texts go to one shop only; category, position and
 * status are shared by every shop of the page or category.
 */
class CmsWriter
{
    public const HOOK_WARNING = 'The %s was created, but a module hooked on its creation failed (details in the shop logs). Check it in the back office before going on; do not create it again.';

    public function __construct(
        private readonly Db $db,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * @param array<string, string> $texts value by column, the same in every language
     *
     * @return array{id: int, warning: string|null}
     */
    public function createPage(int $idShop, array $texts, int $idCategory, bool $active, bool $indexation): array
    {
        $page = new CMS();
        $page->id_cms_category = $idCategory;
        $page->active = $active;
        $page->indexation = $indexation;
        [$texts, $generatedSlug] = $this->withLinkRewrite($texts, 'meta_title', 'title');
        $this->fill($page, $texts, Language::getIDs(false), $idShop);
        $page->id_shop_list = [$idShop];

        return $this->add($page, $idShop, $generatedSlug);
    }

    /**
     * @param array<string, string> $texts value by column, in one language
     */
    public function updatePage(int $idShop, int $idPage, int $idLang, array $texts, ?bool $active, ?bool $indexation): void
    {
        $page = new CMS($idPage, null, $idShop);
        $this->fill($page, $texts, [$idLang], $idShop);
        $page->active = $active ?? (bool) $page->active;
        $page->indexation = $indexation ?? (bool) $page->indexation;
        // Only this list decides which shop's texts are written.
        $page->id_shop_list = [$idShop];
        $this->validate($page, false);
        // Any failure from here is not the agent's: an internal error, and a retry rewrites the same values.
        if (!$page->update()) {
            throw new \RuntimeException(sprintf('The page %d could not be saved.', $idPage));
        }
    }

    /**
     * @param array<string, string> $texts value by column, the same in every language
     *
     * @return array{id: int, warning: string|null}
     */
    public function createCategory(int $idShop, array $texts, int $idParent, bool $active): array
    {
        $category = new CMSCategory();
        $category->id_parent = $idParent;
        $category->active = $active;
        [$texts, $generatedSlug] = $this->withLinkRewrite($texts, 'name', 'name');
        $this->fill($category, $texts, Language::getIDs(false), $idShop);
        $category->id_shop_list = [$idShop];

        return $this->add($category, $idShop, $generatedSlug);
    }

    /**
     * @param array<string, string> $texts value by column, in one language
     */
    public function updateCategory(int $idShop, int $idCategory, int $idLang, array $texts, ?bool $active): void
    {
        $category = new CMSCategory($idCategory, null, $idShop);
        $this->fill($category, $texts, [$idLang], $idShop);
        $category->active = $active ?? (bool) $category->active;
        $category->id_shop_list = [$idShop];
        $this->validate($category, false);
        if (!$category->update()) {
            throw new \RuntimeException(sprintf('The category %d could not be saved.', $idCategory));
        }
    }

    /**
     * Puts a page in a category, at its place in the given order of that category.
     *
     * @param list<int> $order every page of the target category, the moved one included
     */
    public function movePage(int $idShop, int $idPage, int $from, int $to, array $order): void
    {
        $this->db->update('cms', ['id_cms_category' => $to], 'id_cms = ' . $idPage);
        $this->writeOrder('cms', 'id_cms', $order);
        if ($from !== $to) {
            CMS::cleanPositions($from);
        }
        $this->notifyUpdate(new CMS($idPage, null, $idShop));
    }

    /**
     * @param list<int> $order every sub-category of the target parent, the moved one included
     */
    public function moveCategory(int $idShop, int $idCategory, int $from, int $to, array $order): void
    {
        $this->db->update('cms_category', ['id_parent' => $to], 'id_cms_category = ' . $idCategory);
        $this->writeOrder('cms_category', 'id_cms_category', $order);
        if ($from !== $to) {
            CMSCategory::cleanPositions($from);
            $this->refreshDepth($idCategory);
        }
        $this->notifyUpdate(new CMSCategory($idCategory, null, $idShop));
    }

    /**
     * Deletes the page, or only takes it off this shop when other shops have it.
     */
    public function deletePage(int $idShop, int $idPage): void
    {
        $page = new CMS($idPage);
        // The core removes the shop's rows, and the page itself only once no shop has it.
        $page->id_shop_list = [$idShop];
        if (!$page->delete() || $this->stillThere('cms', 'id_cms', $idPage, $idShop)) {
            throw new \RuntimeException(sprintf('The page %d could not be deleted.', $idPage));
        }
    }

    /**
     * Deletes an empty category, or only takes it off this shop when other shops have it.
     */
    public function deleteCategory(int $idShop, int $idCategory): void
    {
        // Never call it on a category with pages or sub-categories: it deletes them all.
        $category = new CMSCategory($idCategory);
        $category->id_shop_list = [$idShop];
        // CMSCategory::delete() returns true whatever happened: check the rows instead.
        $category->delete();
        if ($this->stillThere('cms_category', 'id_cms_category', $idCategory, $idShop)) {
            throw new \RuntimeException(sprintf('The category %d could not be deleted.', $idCategory));
        }
    }

    /**
     * Rewrites the content of ps_linklist blocks (only their "cms" list changes) and clears
     * the module's footer cache, which it only clears itself on its own saves.
     *
     * @param array<int, string> $contents new content by block id
     */
    public function rewriteLinkBlocks(array $contents): void
    {
        if ([] === $contents) {
            return;
        }
        foreach ($contents as $idBlock => $content) {
            $this->db->update('link_block', ['content' => pSQL($content, true)], 'id_link_block = ' . (int) $idBlock);
        }
        try {
            $module = \Module::getInstanceByName('ps_linklist');
            // Its own cache clearing entry point (it clears both footer templates); _clearCache() is protected in ModuleCore.
            if ($module instanceof \Module && method_exists($module, 'hookActionGeneralPageSave')) {
                $module->hookActionGeneralPageSave();
            }
        } catch (\Throwable $e) {
            $this->logger->warning('ps_linklist cache could not be cleared after a CMS page removal: ' . $e->getMessage(), [
                'link_blocks' => implode(',', array_keys($contents)),
            ]);
        }
    }

    /**
     * Adds the object, telling a refused value (before anything is written) from a failure
     * after the INSERT (a module hook), which must not make the agent create it again.
     *
     * @return array{id: int, warning: string|null}
     */
    private function add(CMS|CMSCategory $object, int $idShop, bool $generatedSlug): array
    {
        [$table, $key, $what] = $object instanceof CMS ? ['cms', 'id_cms', 'page'] : ['cms_category', 'id_cms_category', 'category'];
        $this->validate($object, $generatedSlug);
        $warning = null;
        try {
            if (!$object->add()) {
                throw new \RuntimeException(sprintf('The %s could not be saved.', $what));
            }
        } catch (\Throwable $e) {
            $id = (int) $object->id;
            if ($id <= 0 || !$this->isComplete($table, $key, $id, $idShop)) {
                $this->logger->error(sprintf('CMS %s creation failed: %s', $what, $e->getMessage()), [
                    'id_shop' => $idShop,
                    $key => $id > 0 ? $id : null,
                    'file' => $e->getFile() . ':' . $e->getLine(),
                ]);

                throw $e;
            }
            $this->logger->warning(sprintf('CMS %s %d created, but the code run after its INSERT failed: %s', $what, $id, $e->getMessage()), [
                'id_shop' => $idShop,
                $key => $id,
                'exception' => get_class($e),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $warning = sprintf(self::HOOK_WARNING, $what);
        }
        $this->dropOtherShopsTexts($table, $key, (int) $object->id, $idShop);

        return ['id' => (int) $object->id, 'warning' => $warning];
    }

    /**
     * Field validation of the core, run before anything is written so that its refusal can be
     * shown as a field error. A failure later on is not the agent's.
     */
    private function validate(ObjectModel $object, bool $generatedSlug): void
    {
        $message = $object->validateFields(false, true);
        if (true === $message) {
            $message = $object->validateFieldsLang(false, true);
        }
        if (true === $message) {
            return;
        }
        $message = is_string($message) ? $message : 'A value was refused by PrestaShop.';
        if ($generatedSlug && str_contains($message, 'link_rewrite')) {
            throw new InvalidArgumentsException(
                sprintf('PrestaShop refused the URL made from the %s (%s).', $object instanceof CMS ? 'title' : 'name', $message),
                'Call again with an explicit link_rewrite, e.g. "delivery-and-returns".'
            );
        }

        throw new InvalidArgumentsException($message, 'Fix that field and call again.');
    }

    /**
     * @param array<string, string> $texts
     * @param list<int> $languageIds
     */
    private function fill(ObjectModel $object, array $texts, array $languageIds, int $idShop): void
    {
        foreach ($texts as $column => $value) {
            // Only the page content is HTML (TYPE_HTML); a category description is plain text (checked by CmsTexts).
            if ('content' === $column) {
                $value = (string) Tools::purifyHTML($value);
                // Same rule as the core's field validation: iframes when the shop allows them.
                if (!Validate::isCleanHtml($value, (bool) Configuration::get('PS_ALLOW_HTML_IFRAME', null, null, $idShop))
                    || ScriptUrl::htmlHasScriptUrl($value)
                ) {
                    throw new InvalidArgumentsException(
                        sprintf('%s: no <script>, <iframe>, <embed>, on...= attributes or javascript: links.', $column),
                        'Remove the scripts, embeds and event attributes from the HTML (iframes are allowed only when the shop allows them).',
                        [$column => 'unsafe HTML']
                    );
                }
            }
            $values = is_array($object->{$column}) ? $object->{$column} : [];
            foreach ($languageIds as $idLang) {
                $values[(int) $idLang] = $value;
            }
            $object->{$column} = $values;
        }
    }

    /**
     * Makes the URL from the title (or name) when none is given, cut to the column size.
     *
     * @param array<string, string> $texts
     *
     * @return array{array<string, string>, bool} the texts, and whether the URL was made here
     */
    private function withLinkRewrite(array $texts, string $from, string $argument): array
    {
        if ('' !== ($texts['link_rewrite'] ?? '')) {
            return [$texts, false];
        }
        $texts['link_rewrite'] = CmsTexts::truncateSlug((string) Tools::str2url($texts[$from] ?? ''));
        if ('' === $texts['link_rewrite']) {
            throw new InvalidArgumentsException(
                sprintf('No URL can be made from the %s "%s".', $argument, $texts[$from] ?? ''),
                'Call again with a link_rewrite, e.g. "delivery-and-returns".'
            );
        }

        return [$texts, true];
    }

    /**
     * Whether a just added object has all its rows on the shop: main row, shop row and texts.
     */
    private function isComplete(string $table, string $key, int $id, int $idShop): bool
    {
        $where = '`' . $key . '` = ' . $id;

        return (bool) $this->db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . $table . '` WHERE ' . $where, false)
            && (bool) $this->db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . $table . '_shop` WHERE ' . $where . ' AND id_shop = ' . $idShop, false)
            && (bool) $this->db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . $table . '_lang` WHERE ' . $where . ' AND id_shop = ' . $idShop, false);
    }

    /**
     * Whether a deleted object is still on the shop, or still exists while no shop has it.
     */
    private function stillThere(string $table, string $key, int $id, int $idShop): bool
    {
        $where = '`' . $key . '` = ' . $id;
        if ((bool) $this->db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . $table . '_shop` WHERE ' . $where . ' AND id_shop = ' . $idShop, false)) {
            return true;
        }

        return !(bool) $this->db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . $table . '_shop` WHERE ' . $where, false)
            && (bool) $this->db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . $table . '` WHERE ' . $where, false);
    }

    /**
     * Moves are written in SQL: send the hooks update() would, so that caches built on them
     * (ps_mainmenu's menu) are cleared.
     */
    private function notifyUpdate(ObjectModel $object): void
    {
        Hook::exec('actionObjectUpdateAfter', ['object' => $object]);
        Hook::exec('actionObject' . get_class($object) . 'UpdateAfter', ['object' => $object]);
    }

    /**
     * @param list<int> $order
     */
    private function writeOrder(string $table, string $key, array $order): void
    {
        foreach ($order as $position => $id) {
            $this->db->update($table, ['position' => $position], '`' . $key . '` = ' . (int) $id);
        }
    }

    private function refreshDepth(int $idCategory): void
    {
        $db = $this->db;
        $db->execute(
            'UPDATE `' . _DB_PREFIX_ . 'cms_category` c INNER JOIN `' . _DB_PREFIX_ . 'cms_category` p ON p.id_cms_category = c.id_parent'
            . ' SET c.level_depth = p.level_depth + 1 WHERE c.id_cms_category = ' . $idCategory
        );
        foreach ($db->executeS('SELECT id_cms_category FROM `' . _DB_PREFIX_ . 'cms_category` WHERE id_parent = ' . $idCategory) ?: [] as $child) {
            $this->refreshDepth((int) $child['id_cms_category']);
        }
    }

    // add() writes the texts for every shop, even those the item is not on.
    private function dropOtherShopsTexts(string $table, string $key, int $id, int $idShop): void
    {
        $this->db->delete($table . '_lang', '`' . $key . '` = ' . $id . ' AND id_shop <> ' . $idShop);
    }
}
