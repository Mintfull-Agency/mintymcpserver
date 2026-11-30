<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Configuration;
use Db;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Support\ScriptUrl;
use Product;
use Tools;
use Validate;

/**
 * Reads and writes the native texts of a product (name, summary, description, SEO) in one
 * language, on one shop: product texts are stored per shop, the other shops keep theirs.
 */
class ProductTextWriter
{
    /**
     * Texts of the given products in a language, by product id. Products not on the shop
     * are left out.
     *
     * @param list<int> $productIds
     *
     * @return array<int, array{reference: string, texts: array<string, string>}>
     */
    public function texts(int $idShop, int $idLang, array $productIds): array
    {
        if ([] === $productIds) {
            return [];
        }
        $columns = implode(', ', array_map(static fn (string $c): string => 'pl.`' . $c . '`', ProductTexts::columnNames()));
        $rows = Db::getInstance()->executeS(
            'SELECT p.id_product, p.reference, ' . $columns . ' FROM `' . _DB_PREFIX_ . 'product` p'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON ps.id_product = p.id_product AND ps.id_shop = ' . $idShop
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.id_product = p.id_product AND pl.id_shop = ' . $idShop . ' AND pl.id_lang = ' . $idLang
            . ' WHERE p.id_product IN (' . implode(',', array_map('intval', $productIds)) . ')'
        ) ?: [];

        $texts = [];
        foreach ($rows as $row) {
            $byField = [];
            foreach (ProductTexts::columnNames() as $column) {
                $byField[ProductTexts::fieldName($column)] = (string) ($row[$column] ?? '');
            }
            $texts[(int) $row['id_product']] = ['reference' => (string) $row['reference'], 'texts' => $byField];
        }

        return $texts;
    }

    /**
     * The HTML columns purified and checked, and the summary's length checked against the shop's
     * limit, as they will be stored: called on every entry before anything is written (dry run
     * included), so that a refused text never stops a batch half-way.
     *
     * @param array<string, string> $columns value by column
     *
     * @return array<string, string>
     */
    public function cleanHtml(int $idShop, array $columns): array
    {
        foreach (['description', 'description_short'] as $column) {
            if (!isset($columns[$column])) {
                continue;
            }
            $columns[$column] = (string) Tools::purifyHTML($columns[$column]);
            // Same rule as the core's field validation: iframes when the shop allows them.
            if (!Validate::isCleanHtml($columns[$column], (bool) Configuration::get('PS_ALLOW_HTML_IFRAME', null, null, $idShop))
                || ScriptUrl::htmlHasScriptUrl($columns[$column])
            ) {
                throw new InvalidArgumentsException(sprintf('%s: no <script>, <iframe>, <embed>, on...= attributes or javascript: links.', ProductTexts::fieldName($column)));
            }
        }
        if (isset($columns['description_short'])) {
            ProductTexts::assertSummaryLength($columns['description_short'], (int) Configuration::get('PS_PRODUCT_SHORT_DESC_LIMIT', null, null, $idShop));
        }

        return $columns;
    }

    /**
     * Writes the given columns of one language on one shop, and nothing else: a partial update,
     * as the core's product repository does (setFieldsToUpdate + id_shop_list). A full update
     * would copy this shop's prices and status into the product table and re-validate every language.
     * The product hooks (actionProductUpdate, actionObjectProductUpdateAfter...) still run.
     *
     * @param array<string, string> $columns value by column, in one language, HTML already cleaned
     */
    public function update(int $idShop, int $idProduct, int $idLang, array $columns): void
    {
        // Loaded in the one language written: the core would otherwise save every language.
        $product = new Product($idProduct, false, $idLang, $idShop);
        if (!Validate::isLoadedObject($product)) {
            throw new NotFoundException(sprintf('No product %d on this shop.', $idProduct));
        }
        foreach ($columns as $column => $value) {
            $product->{$column} = $value;
        }
        // A language the product has no texts in yet gets a full row.
        $hasRow = (bool) Db::getInstance()->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'product_lang`'
            . ' WHERE id_product = ' . $idProduct . ' AND id_lang = ' . $idLang . ' AND id_shop = ' . $idShop
        );
        $toUpdate = [];
        foreach ($hasRow ? array_keys($columns) : ProductTexts::columnNames() as $column) {
            $toUpdate[$column] = [$idLang => true];
        }
        $product->setFieldsToUpdate($toUpdate);
        // Only this list decides which shop's texts are written.
        $product->id_shop_list = [$idShop];

        // A PrestaShopException (field validation, SQL, a module's hook) goes up as is: the tool
        // logs its message and tells the agent which products were already written.
        if (!$product->update()) {
            throw new ToolException(sprintf('Product %d could not be saved.', $idProduct));
        }
    }
}
