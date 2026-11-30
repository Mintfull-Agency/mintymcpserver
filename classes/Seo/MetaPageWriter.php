<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Writes the texts of one of the shop's own pages (ps_meta) through the core Meta object,
 * on one shop only, so that its hooks run and the other shops keep their texts.
 */
class MetaPageWriter
{
    private const COLUMNS = ['title' => 'meta_title', 'description' => 'meta_description', 'url_rewrite' => 'link_rewrite'];

    /**
     * @param array<int, array<string, string>> $texts column => value, by language id
     *
     * @return bool false when the texts were saved but .htaccess, which Meta::update() rewrites
     *              after each change, could not be
     *
     * @throws \Mintfull\MintyMcpServer\Exception\InvalidArgumentsException when a value breaks a rule of the back office
     * @throws ToolException when the texts were not saved
     */
    public function update(int $idMeta, int $idShop, array $texts): bool
    {
        $meta = new \Meta($idMeta, null, $idShop);
        foreach ($texts as $idLang => $columns) {
            foreach ($columns as $column => $value) {
                $meta->{$column}[$idLang] = $value;
            }
        }
        $meta->id_shop_list = [$idShop];
        ObjectValidator::assertValid($meta, self::COLUMNS);
        if ($meta->update()) {
            return true;
        }

        // Meta::update() answers false both when the texts were not saved and when only the
        // .htaccess file could not be rewritten afterwards: read them back to tell which.
        $saved = new \Meta($idMeta, null, $idShop);
        foreach ($texts as $idLang => $columns) {
            foreach ($columns as $column => $value) {
                if ((string) ($saved->{$column}[$idLang] ?? '') !== $value) {
                    throw new ToolException(
                        'PrestaShop could not save the texts of the page. Nothing was changed.',
                        'Read the page again with seo_list_meta_pages, then try again or change it from the back office.'
                    );
                }
            }
        }

        return false;
    }
}
