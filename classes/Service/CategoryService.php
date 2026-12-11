<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Dto\EntityChanges;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Product categories through the Category ObjectModel (nested tree, shop association and
 * actionObjectCategory* / actionCategory* hooks handled by the core).
 */
class CategoryService
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly LanguageResolver $languages,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $idCategory, int $idShop): array
    {
        $category = $this->load($idCategory, $idShop);
        $translations = [];
        foreach ($this->languages->languages($idShop) as $language) {
            $id = $language['id_lang'];
            $translations[$language['iso_code']] = [
                'name' => (string) ($category->name[$id] ?? ''),
                'description' => (string) ($category->description[$id] ?? ''),
                'link_rewrite' => (string) ($category->link_rewrite[$id] ?? ''),
                'meta_title' => (string) ($category->meta_title[$id] ?? ''),
                'meta_description' => (string) ($category->meta_description[$id] ?? ''),
            ];
        }

        return [
            'id_category' => (int) $category->id,
            'id_parent' => (int) $category->id_parent,
            'active' => (bool) $category->active,
            'depth' => (int) $category->level_depth,
            'translations' => $translations,
            'url' => \Context::getContext()->link->getCategoryLink($category, null, null, null, $idShop),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(EntityChanges $changes, ?int $idParent, int $idShop): array
    {
        $names = $changes->langFields['name'] ?? [];
        $defaultIdLang = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
        if ('' === trim((string) ($names[$defaultIdLang] ?? ''))) {
            throw new InvalidArgumentsException('Argument "name" is required, at least in the shop default language.', 'Pass the category name.');
        }

        $category = new \Category(null, null, $idShop);
        $category->id_parent = $idParent ?? (int) \Configuration::get('PS_HOME_CATEGORY', null, null, $idShop);
        $category->active = true;
        $changes->applyTo($category);
        $this->assertParent((int) $category->id_parent, $idShop, null);
        $this->fillLanguages($category, $idShop, $defaultIdLang);
        ObjectValidator::assertValid($category, ['id_parent' => 'id_parent']);

        if (!$category->add()) {
            throw new ToolException('PrestaShop could not save the new category (database error).', 'Nothing was created. Retry in a moment.');
        }

        return ['created' => true] + $this->get((int) $category->id, $idShop);
    }

    /**
     * @return array<string, mixed>
     */
    public function update(int $idCategory, EntityChanges $changes, int $idShop, \Employee $employee): array
    {
        if ($changes->isEmpty()) {
            throw new InvalidArgumentsException('Nothing to update: pass at least one field to change.', 'Add the fields to change, for example name or active.');
        }

        $category = $this->load($idCategory, $idShop);
        $this->assertManageable($idCategory, $employee);
        $changes->applyTo($category);
        if ($changes->has('id_parent')) {
            $this->assertParent((int) $category->id_parent, $idShop, $category);
        }
        if (isset($changes->langFields['link_rewrite'])) {
            $category->link_rewrite = array_map(static fn (string $slug): string => \Tools::str2url($slug), $category->link_rewrite);
        }
        ObjectValidator::assertValid($category, ['id_parent' => 'id_parent']);

        if (!$category->update()) {
            throw new ToolException('PrestaShop could not save the category changes (database error).', 'The category was not changed. Retry in a moment.');
        }

        return ['updated' => true] + $this->get($idCategory, $idShop);
    }

    /**
     * Deletes a category and its subcategories, as the back office does. Products are kept: those
     * left without any category, or whose main category disappears, are moved to the parent category.
     *
     * @return array<string, mixed>
     */
    public function delete(int $idCategory, int $idShop, \Employee $employee, bool $dryRun = false, int $idLang = 0): array
    {
        $category = $this->load($idCategory, $idShop);
        $this->assertManageable($idCategory, $employee);
        if ($category->isRootCategoryForAShop() || $idCategory === (int) \Configuration::get('PS_HOME_CATEGORY', null, null, $idShop)
            || (int) $category->id_parent === 0
        ) {
            throw new ForbiddenException('The root and home categories of a shop cannot be deleted.', 'Delete or disable its subcategories instead.');
        }

        $idParent = (int) $category->id_parent;
        $affected = $this->catalog->productsOfCategoryTree($category, $idShop);
        $deletedIds = $this->catalog->categoryTreeIds($category);

        if ($dryRun) {
            $names = (array) $category->name;

            return [
                'dry_run' => true,
                'id_category' => $idCategory,
                'name' => (string) ($names[$idLang] ?? reset($names)),
                'subcategories' => count($deletedIds) - 1,
                'products_in_tree' => count($affected),
                'id_parent' => $idParent,
                'note' => 'The category and its subcategories would be deleted; their products are kept and moved to the parent category '
                    . 'when they lose their main category or all their categories. This cannot be undone: category_update with active=false '
                    . 'hides it instead. Call again with dry_run=false once the user has confirmed.',
            ];
        }

        // The core removes the products from the deleted categories by SQL: the history reads their
        // categories first (traceability: a change with a deletion is not undone).
        $recording = ChangeCapture::active();
        foreach (null === $recording ? [] : $affected as $idProduct) {
            $recording->productLinksWillChange((int) $idProduct, ProductLinks::CATEGORIES);
        }
        if (!$category->delete()) {
            throw new ToolException('PrestaShop refused to delete the category.', 'Disable it instead (category_update with active=false).');
        }

        $moved = 0;
        foreach ($affected as $idProduct) {
            $product = new \Product($idProduct, false, null, $idShop);
            if (!\Validate::isLoadedObject($product)) {
                continue;
            }
            $changed = false;
            if (in_array((int) $product->id_category_default, $deletedIds, true)) {
                $product->id_category_default = $idParent;
                $changed = true;
            }
            if ([] === $product->getCategories() || $changed) {
                $product->addToCategories([$idParent]);
            }
            if ($changed) {
                $product->update();
                ++$moved;
            }
        }

        return [
            'deleted' => true,
            'id_category' => $idCategory,
            'deleted_subcategories' => count($deletedIds) - 1,
            'products_moved_to_parent' => $moved,
            'id_parent' => $idParent,
        ];
    }

    private function load(int $idCategory, int $idShop): \Category
    {
        if ([] !== $this->catalog->missingCategories([$idCategory], $idShop)) {
            throw new NotFoundException(sprintf('Category #%d does not exist in this shop.', $idCategory), 'Find the right id with categories_list.');
        }

        return new \Category($idCategory, null, $idShop);
    }

    private function assertParent(int $idParent, int $idShop, ?\Category $moved): void
    {
        if ([] !== $this->catalog->missingCategories([$idParent], $idShop)) {
            throw new InvalidArgumentsException(sprintf('Parent category #%d does not exist in this shop.', $idParent), 'Pick a parent with categories_list.', ['id_parent' => 'unknown']);
        }
        if (null !== $moved) {
            $parent = new \Category($idParent);
            if ((int) $parent->nleft >= (int) $moved->nleft && (int) $parent->nright <= (int) $moved->nright) {
                throw new InvalidArgumentsException('A category cannot be moved under itself or one of its subcategories.', 'Pick a parent outside this branch.', ['id_parent' => 'inside the moved branch']);
            }
        }
    }

    private function assertManageable(int $idCategory, \Employee $employee): void
    {
        ShopAuthority::assertManagesAll($this->catalog->categoryShopIds($idCategory), $employee, 'category');
    }

    private function fillLanguages(\Category $category, int $idShop, int $defaultIdLang): void
    {
        $names = is_array($category->name) ? $category->name : [];
        $slugs = is_array($category->link_rewrite) ? $category->link_rewrite : [];
        foreach ($this->languages->languageIds($idShop) as $id) {
            if ('' === trim((string) ($names[$id] ?? ''))) {
                $names[$id] = (string) $names[$defaultIdLang];
            }
            $slugs[$id] = \Tools::str2url('' !== (string) ($slugs[$id] ?? '') ? (string) $slugs[$id] : (string) $names[$id]);
        }
        $category->name = $names;
        $category->link_rewrite = $slugs;
    }
}
