<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\ShopAdmin\CacheClearer;
use Mintfull\MintyMcpServer\ShopAdmin\ThemeReader;
use Mintfull\MintyMcpServer\ShopAdmin\ThemeWriter;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Design > Theme & Logo: the theme of the shop and the layout of each page ("Choose layouts").
 *
 * Layouts are stored per shop (config/themes/<theme>/shop<id>.json): a change touches this shop only.
 * Switching, installing or deleting themes and logos are out of scope.
 */
final class ThemeTools implements ToolProviderInterface
{
    public function __construct(
        private readonly ThemeReader $reader,
        private readonly ThemeWriter $writer,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $reader = new ThemeReader($db);

        return new self($reader, new ThemeWriter($reader, new CacheClearer($logger)), new LanguageResolver(), $logger);
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'theme_get',
                'Theme: read the theme and page layouts',
                'The theme of this shop (name, version, author, parent theme of a child theme), the other themes on the server, the layouts it offers '
                . 'and the layout of every page of Design > Theme & Logo > Choose layouts (uses_default when the page has no setting of its own).',
                ['language' => Schema::language()],
                [],
                Capability::THEME_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getTheme($args, $ctx)
            ),
            new ToolDefinition(
                'theme_set_page_layout',
                'Theme: change the layout of a page',
                'Set the layout of one page of this shop\'s theme (e.g. product page in full width), as Choose layouts + Save. Other pages keep theirs; '
                . 'other shops are not affected. Take page and layout from theme_get. Run it first with dry_run true (the default), show the user the '
                . 'change and wait for their go. The Smarty cache is cleared afterwards.',
                [
                    'page' => Schema::string('Page name (meta page), as theme_get returns it in pages[].page, e.g. "product".'),
                    'layout' => Schema::string('Layout key offered by the theme, e.g. "layout-full-width".'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing changes.', true),
                ],
                ['page', 'layout'],
                Capability::THEME_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->setPageLayout($args, $ctx),
                readOnly: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getTheme(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
        $theme = $this->reader->read($ctx->idShop);
        $pages = [];
        foreach ($this->reader->pages($ctx->idShop, $idLang) as $page) {
            $own = $theme['page_layouts'][$page['page']] ?? null;
            $pages[] = [
                'page' => $page['page'],
                'title' => '' === $page['title'] ? $page['page'] : $page['title'],
                'description' => $page['description'],
                'layout' => $own ?? $theme['default_layout'],
                'uses_default' => null === $own,
            ];
        }
        $layouts = [];
        foreach ($theme['available_layouts'] as $key => $layout) {
            $layouts[] = ['layout' => $key] + $layout;
        }

        return [
            'theme' => [
                'name' => $theme['name'],
                'display_name' => $theme['display_name'],
                'version' => $theme['version'],
                'author' => $theme['author'],
                'parent' => $theme['parent'],
            ],
            'other_themes' => array_values(array_diff($this->reader->installedThemes(), [$theme['name']])),
            'default_layout' => $theme['default_layout'],
            'available_layouts' => $layouts,
            'pages' => $pages,
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function setPageLayout(Args $args, AuthContext $ctx): array
    {
        $page = trim($args->requireString('page', 64));
        $layout = trim($args->requireString('layout', 64));
        $dryRun = (bool) $args->bool('dry_run', true);
        if (defined('_PS_MODE_DEMO_') && constant('_PS_MODE_DEMO_')) {
            throw new ForbiddenException('The shop runs in demo mode: the theme cannot be changed.', 'Nothing to do: demo shops refuse this change in the back office too.');
        }
        $theme = $this->reader->read($ctx->idShop);
        if (!isset($theme['available_layouts'][$layout])) {
            throw new InvalidArgumentsException(
                sprintf('The theme %s has no layout "%s". Offered: %s.', $theme['name'], $layout, implode(', ', array_keys($theme['available_layouts']))),
                'Pick one of the layouts listed by theme_get.',
                ['layout' => 'unknown layout']
            );
        }
        $pages = array_column($this->reader->pages($ctx->idShop, $ctx->idLang), 'page');
        if (!in_array($page, $pages, true)) {
            throw new InvalidArgumentsException(
                sprintf('"%s" is not a page of Choose layouts.', $page),
                'Take the page name from pages[].page of theme_get (e.g. "product", "category", "index").',
                ['page' => 'unknown page']
            );
        }
        ShopAuthority::assertManagesAll([$ctx->idShop], $ctx->employee, 'theme');
        $previous = $theme['page_layouts'][$page] ?? $theme['default_layout'];
        $report = ['page' => $page, 'theme' => $theme['name'], 'previous_layout' => $previous, 'layout' => $layout];
        if ($previous === $layout && isset($theme['page_layouts'][$page])) {
            return ['changed' => false, 'reason' => 'The page already has this layout.'] + $report;
        }
        if ($dryRun) {
            return $report + [
                'dry_run' => true,
                'effect' => 'Only this page of this shop changes; the Smarty cache is cleared, so the first pages are slower.',
            ];
        }

        $this->writer->setPageLayout($ctx->idShop, $page, $layout);
        $this->logger->info(sprintf('Theme %s: page %s set to layout %s (was %s)', $theme['name'], $page, $layout, $previous), [
            'id_shop' => $ctx->idShop,
            'id_employee' => (int) $ctx->employee->id,
        ]);

        return ['changed' => true] + $report;
    }
}
