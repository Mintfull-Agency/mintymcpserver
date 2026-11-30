<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * Public addresses of the shop's pages, as the storefront builds them (core Link).
 */
class SeoLinks
{
    public function product(int $idProduct, int $idLang, int $idShop, int $idProductAttribute = 0): string
    {
        return (string) $this->link()->getProductLink($idProduct, null, null, null, $idLang, $idShop, $idProductAttribute);
    }

    public function category(int $idCategory, int $idLang, int $idShop): string
    {
        return (string) $this->link()->getCategoryLink($idCategory, null, $idLang, null, $idShop);
    }

    public function cms(int $idCms, string $linkRewrite, int $idLang, int $idShop): string
    {
        return (string) $this->link()->getCMSLink($idCms, '' === $linkRewrite ? null : $linkRewrite, null, $idLang, $idShop);
    }

    /**
     * A page of ps_meta: a front controller, or "module-<module>-<controller>".
     */
    public function page(string $page, int $idLang, int $idShop): string
    {
        if (1 === preg_match('/^module-([a-zA-Z0-9_]+)-([a-zA-Z0-9_]+)$/', $page, $match)) {
            return (string) $this->link()->getModuleLink($match[1], $match[2], [], true, $idLang, $idShop);
        }

        return (string) $this->link()->getPageLink($page, true, $idLang, null, false, $idShop);
    }

    public function home(int $idLang, int $idShop): string
    {
        return $this->page('index', $idLang, $idShop);
    }

    private function link(): \Link
    {
        return \Context::getContext()->link ?? new \Link();
    }
}
