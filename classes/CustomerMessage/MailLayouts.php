<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PrestaShop\PrestaShop\Core\MailTemplate\Layout\Layout;
use PrestaShop\PrestaShop\Core\MailTemplate\Layout\LayoutInterface;
use PrestaShop\PrestaShop\Core\MailTemplate\MailTemplateRendererInterface;
use PrestaShop\PrestaShop\Core\MailTemplate\ThemeCatalogInterface;
use PrestaShop\PrestaShop\Core\MailTemplate\ThemeInterface;

/**
 * The mail templates of the messages to customers, built from the shop's e-mail theme
 * (Design > Email Theme) like the core e-mails:
 * - the layouts (mails/themes/<theme>/*.html.twig) extend the theme components, so the header,
 *   footer, fonts and colours are the shop's;
 * - actionListMailThemes adds them to every e-mail theme: "Generate emails" in the back office and
 *   a new language rebuild them with the core ones, into mails/<iso>/ of the module;
 * - install and upgrade build them for the theme in use, only for the languages that have no file
 *   yet: the module translations are not loaded in the request of an install, so a template built
 *   then would carry the English fixed texts; the files shipped in mails/en and mails/fr stay until
 *   "Generate emails", which runs once the translations are loaded.
 *
 * A theme other than classic gets the modern layouts (the only ones whose components are known).
 * mails/en and mails/fr hold files built from modern, used until a generation runs; a shop changes
 * them by copying them into themes/<theme>/modules/mintymcpserver/mails/<iso>/.
 */
final class MailLayouts
{
    private const KNOWN_THEMES = ['modern', 'classic'];

    private function __construct()
    {
    }

    /**
     * actionListMailThemes: adds the layouts of the module to each e-mail theme.
     *
     * @param iterable<mixed> $themes
     */
    public static function addToThemes(iterable $themes): void
    {
        foreach ($themes as $theme) {
            if (!$theme instanceof ThemeInterface) {
                continue;
            }
            $layouts = $theme->getLayouts();
            foreach (MessageType::templates() as $name) {
                if (null !== self::findLayout($theme, $name)) {
                    continue;
                }
                $layouts->add(new Layout($name, self::layoutPath($theme->getName(), $name), '', CustomerMailer::MODULE_NAME));
            }
        }
    }

    /**
     * Twig name of a layout. The folder is mails/themes/<theme>/ as in the core, so the renderer
     * treats it as the core layouts of that theme (modern is not run through the CSS inliner).
     */
    public static function layoutPath(string $themeName, string $name): string
    {
        $folder = in_array($themeName, self::KNOWN_THEMES, true) ? $themeName : 'modern';

        return '@Modules/' . CustomerMailer::MODULE_NAME . '/mails/themes/' . $folder . '/' . $name . '.html.twig';
    }

    /**
     * Builds the templates of the module with the e-mail theme in use, for the installed languages
     * that have none in mails/<iso>/ (never over a file there: see the class comment). Never fails
     * the install: without the Symfony container (or on any error) "Generate emails" in the back
     * office builds them later.
     *
     * @return int number of languages built
     */
    public static function generate(ModuleLogger $logger): int
    {
        try {
            $container = class_exists(\PrestaShop\PrestaShop\Adapter\SymfonyContainer::class)
                ? \PrestaShop\PrestaShop\Adapter\SymfonyContainer::getInstance()
                : null;
            if (null === $container) {
                $logger->warning('Customer messages: no Symfony container here, the e-mail templates were not built from the e-mail theme (the shipped ones stay; "Generate emails" in Design > Email Theme builds them).');

                return 0;
            }
            /** @var ThemeCatalogInterface $catalog */
            $catalog = $container->get('prestashop.core.mail_template.theme_catalog');
            /** @var MailTemplateRendererInterface $renderer */
            $renderer = $container->get('prestashop.core.mail_template.mail_template_renderer');
            $languages = $container->get('prestashop.core.admin.lang.repository');

            $themeName = (string) \Configuration::get('PS_MAIL_THEME', null, null, null, 'modern');
            $theme = $catalog->getByName('' !== $themeName ? $themeName : 'modern');
            // The hook may not be registered yet when this runs during the install.
            self::addToThemes([$theme]);

            $built = 0;
            foreach (\Language::getLanguages(false) as $row) {
                $language = $languages->getOneByLocaleOrIsoCode((string) $row['iso_code']);
                if (null === $language) {
                    continue;
                }
                $wrote = false;
                foreach (MessageType::templates() as $name) {
                    $layout = self::findLayout($theme, $name);
                    if (null === $layout || self::exists((string) $row['iso_code'], $name)) {
                        continue;
                    }
                    self::write((string) $row['iso_code'], $name, $renderer->renderHtml($layout, $language), $renderer->renderTxt($layout, $language));
                    $wrote = true;
                }
                $built += $wrote ? 1 : 0;
            }

            return $built;
        } catch (\Throwable $e) {
            $logger->error('Customer messages: the e-mail templates could not be built from the e-mail theme, the shipped ones stay: ' . $e->getMessage());

            return 0;
        }
    }

    private static function findLayout(ThemeInterface $theme, string $name): ?LayoutInterface
    {
        foreach ($theme->getLayouts() as $layout) {
            if ($layout instanceof LayoutInterface && $layout->getName() === $name && CustomerMailer::MODULE_NAME === $layout->getModuleName()) {
                return $layout;
            }
        }

        return null;
    }

    /**
     * A template of the module already in mails/<iso>/ (shipped, or built by "Generate emails").
     */
    public static function exists(string $iso, string $name, ?string $root = null): bool
    {
        $folder = ($root ?? dirname(__DIR__, 2)) . '/mails/' . $iso;

        return is_file($folder . '/' . $name . '.html') || is_file($folder . '/' . $name . '.txt');
    }

    private static function write(string $iso, string $name, string $html, string $txt): void
    {
        if (1 !== preg_match('/^[a-z]{2,3}(-[a-z]{2,4})?$/i', $iso)) {
            return;
        }
        $folder = dirname(__DIR__, 2) . '/mails/' . $iso;
        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new \RuntimeException(sprintf('The folder mails/%s could not be created.', $iso));
        }
        if (!is_file($folder . '/index.php')) {
            copy(dirname(__DIR__, 2) . '/mails/index.php', $folder . '/index.php');
        }
        if (false === file_put_contents($folder . '/' . $name . '.html', $html) || false === file_put_contents($folder . '/' . $name . '.txt', $txt)) {
            throw new \RuntimeException(sprintf('The template mails/%s/%s could not be written.', $iso, $name));
        }
    }
}
