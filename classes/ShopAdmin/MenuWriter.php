<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Db;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Writes the main menu as the configuration page of ps_mainmenu does: the item list of the shop
 * through Configuration::updateValue() for that shop only (submitBlocktopmenu), custom links in
 * the module's own tables with the columns of Ps_MenuTopLinks::add() / update(), then the module's
 * menu cache is emptied so the storefront shows the change at once.
 */
class MenuWriter
{
    public function __construct(
        private readonly Db $db,
        private readonly ShopDirectory $shops,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * @param list<string> $codes
     */
    public function saveItems(int $idShop, array $codes): void
    {
        // Reported by hand: PrestaShop before 9.1.0 runs no hook on configuration writes.
        ChangeCapture::active()?->configurationWillChange(MenuRepository::ITEMS_KEY, false, $this->shops->groupOf($idShop), $idShop);
        if (!\Configuration::updateValue(MenuRepository::ITEMS_KEY, implode(',', $codes), false, $this->shops->groupOf($idShop), $idShop)) {
            throw new \RuntimeException('The menu items could not be saved.');
        }
    }

    /**
     * Creates a custom link of the shop, one text row per language (Ps_MenuTopLinks::add()).
     *
     * @param array<int, array{label: string, url: string}> $texts by language id
     */
    public function addLink(int $idShop, bool $newWindow, array $texts): int
    {
        if (!$this->db->insert('linksmenutop', ['new_window' => (int) $newWindow, 'id_shop' => $idShop])) {
            throw new \RuntimeException('The custom link could not be created.');
        }
        $idLink = (int) $this->db->Insert_ID();
        foreach ($texts as $idLang => $text) {
            if (!$this->insertText($idLink, (int) $idLang, $idShop, $text)) {
                // No link left without its texts: the module would show an empty item.
                $this->db->delete('linksmenutop_lang', 'id_linksmenutop = ' . $idLink);
                $this->db->delete('linksmenutop', 'id_linksmenutop = ' . $idLink);
                throw new \RuntimeException('The texts of the custom link could not be saved: the link was not created.');
            }
        }

        return $idLink;
    }

    /**
     * Changes the given texts and the new window flag of a custom link of the shop; a language
     * without a row yet gets one (Ps_MenuTopLinks::update() only updates).
     *
     * @param array<int, array{label: string, url: string}> $texts by language id, complete for each language given
     * @param list<int> $existing languages that already have a row on the shop
     */
    public function updateLink(int $idLink, int $idShop, ?bool $newWindow, array $texts, array $existing): void
    {
        $saved = null === $newWindow
            || $this->db->update('linksmenutop', ['new_window' => (int) $newWindow], 'id_linksmenutop = ' . $idLink . ' AND id_shop = ' . $idShop);
        foreach ($texts as $idLang => $text) {
            $saved = $saved && (in_array((int) $idLang, $existing, true)
                ? $this->db->update(
                    'linksmenutop_lang',
                    ['label' => pSQL($text['label']), 'link' => pSQL($text['url'])],
                    'id_linksmenutop = ' . $idLink . ' AND id_lang = ' . (int) $idLang . ' AND id_shop = ' . $idShop
                )
                : $this->insertText($idLink, (int) $idLang, $idShop, $text));
        }
        if (!$saved) {
            throw new \RuntimeException(sprintf('The custom link %d could not be fully saved: read it again with menu_list.', $idLink));
        }
    }

    /**
     * Empties the module's menu cache through its public hook, as its own saves do.
     */
    public function clearMenuCache(): void
    {
        try {
            $module = \Module::getInstanceByName(MenuRepository::MODULE);
            if ($module instanceof \Module && method_exists($module, 'hookActionCategoryUpdate')) {
                $module->hookActionCategoryUpdate([]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('ps_mainmenu cache could not be cleared after a menu change: ' . $e->getMessage());
        }
    }

    /**
     * @param array{label: string, url: string} $text
     */
    private function insertText(int $idLink, int $idLang, int $idShop, array $text): bool
    {
        return $this->db->insert('linksmenutop_lang', [
            'id_linksmenutop' => $idLink,
            'id_lang' => $idLang,
            'id_shop' => $idShop,
            'label' => pSQL($text['label']),
            'link' => pSQL($text['url']),
        ]);
    }
}
