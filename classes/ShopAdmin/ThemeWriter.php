<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use PrestaShop\PrestaShop\Core\Addon\Theme\Theme;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Sets the layout of one page of the shop's theme, as "Choose layouts" + Save does
 * (ThemePageLayoutsCustomizer): the whole layout list goes back to Theme::setPageLayouts(), the
 * shop's own config file is written as ThemeManager::saveTheme() does, then the Smarty cache is cleared.
 */
class ThemeWriter
{
    public function __construct(
        private readonly ThemeReader $reader,
        private readonly CacheClearer $cache,
    ) {
    }

    public function setPageLayout(int $idShop, string $page, string $layout): void
    {
        $theme = $this->reader->load($idShop);
        $layouts = $theme->getPageLayouts();
        $layouts = is_array($layouts) ? $layouts : [];
        // setPageLayouts() replaces the whole list: every other page keeps its setting.
        $layouts[$page] = $layout;
        $theme->setPageLayouts($layouts);
        $this->save($theme, $idShop);
        $this->cache->clearSmarty();
    }

    /**
     * What ThemeManager::saveTheme() writes (config/themes/<theme>/shop<id>.json, the whole theme
     * configuration), without building a ThemeManager: from PrestaShop 9.1 its builder also builds
     * the module manager, which refreshes the CA bundle over the network and, with the experimental
     * front container, asks it for a back-office service. The file is replaced atomically (pages
     * keep reading it meanwhile) and a failed write is reported, where saveTheme() ignores it.
     */
    private function save(Theme $theme, int $idShop): void
    {
        $file = _PS_CONFIG_DIR_ . 'themes/' . $theme->getName() . '/shop' . $idShop . '.json';
        $json = json_encode($theme->get(null));
        if (false === $json) {
            throw new \RuntimeException('The theme settings could not be encoded: ' . json_last_error_msg());
        }
        try {
            (new Filesystem())->dumpFile($file, $json);
        } catch (IOException $e) {
            throw new \RuntimeException(sprintf('The theme settings of the shop could not be written to %s: %s', $file, $e->getMessage()), 0, $e);
        }
    }
}
