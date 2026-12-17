<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Dto\EntityChanges;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\CategoryService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Support\ScriptUrl;

final class CategoryTools implements ToolProviderInterface
{
    private const LANG_FIELDS = ['name' => 128, 'description' => 0, 'meta_title' => 255, 'meta_description' => 512, 'link_rewrite' => 128];

    public function __construct(
        private readonly CategoryService $categories,
        private readonly LanguageResolver $languages,
    ) {
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'category_get',
                'Get a category',
                'Returns a product category with its texts in every language and its public URL.',
                ['id_category' => Schema::id('Category id.')],
                ['id_category'],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->categories->get($args->requireInt('id_category', 1), $ctx->idShop)
            ),
            new ToolDefinition(
                'category_create',
                'Create a category',
                'Creates a product category, enabled by default, under id_parent (default: Home). '
                . 'A plain string for a text fills every language; use {"fr": "...", "en": "..."} for translations. The URL is generated from the name.',
                $this->properties() + ['id_parent' => Schema::id('Parent category (see categories_list). Defaults to Home.')],
                ['name'],
                Capability::CATEGORIES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->categories->create(
                    $this->changes($args, $ctx, true),
                    $args->int('id_parent', null, 1),
                    $ctx->idShop
                ),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'category_update',
                'Update a category',
                'Updates only the fields passed. A plain string for a text changes only the shop default language. '
                . 'id_parent moves the category (with its subcategories).',
                ['id_category' => Schema::id('Category id.')] + $this->properties() + ['id_parent' => Schema::id('New parent category.')],
                ['id_category'],
                Capability::CATEGORIES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->categories->update(
                    $args->requireInt('id_category', 1),
                    $this->changes($args, $ctx, false),
                    $ctx->idShop,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true
            ),
            new ToolDefinition(
                'category_delete',
                'Delete a category',
                'Deletes a category and its subcategories, as in the back office. Products are kept and moved to the parent category '
                . 'when they lose their main category or all their categories. This cannot be undone: prefer active=false to hide it. '
                . 'Runs as a dry run by default: show the user how many subcategories and products it touches, then call again with '
                . 'dry_run=false once they confirm.',
                [
                    'id_category' => Schema::id('Category id.'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_TRUE, true),
                ],
                ['id_category'],
                Capability::CATEGORIES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->categories->delete(
                    $args->requireInt('id_category', 1),
                    $ctx->idShop,
                    $ctx->employee,
                    (bool) $args->bool('dry_run', true)
                ),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function properties(): array
    {
        return [
            'name' => Schema::translatable('Category name.'),
            'description' => Schema::translatable('Description (HTML allowed).'),
            'meta_title' => Schema::translatable('SEO title.'),
            'meta_description' => Schema::translatable('SEO meta description.'),
            'link_rewrite' => Schema::translatable('Friendly URL slug.'),
            'active' => Schema::boolean('Visible on the shop.'),
        ];
    }

    private function changes(Args $args, AuthContext $ctx, bool $creation): EntityChanges
    {
        $defaultIdLang = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $ctx->idShop);
        $lang = [];
        foreach (self::LANG_FIELDS as $field => $max) {
            if ($args->has($field)) {
                $lang[$field] = $this->languages->toLangValues($args->raw($field), $field, $ctx->idShop, $defaultIdLang, $creation, $max);
                if ('description' === $field) {
                    self::assertNoScriptUrl($lang[$field], $field);
                }
            }
        }
        $scalar = [];
        if ($args->has('active')) {
            $scalar['active'] = (bool) $args->bool('active');
        }
        if (!$creation && $args->has('id_parent')) {
            $scalar['id_parent'] = (int) $args->int('id_parent', null, 1);
        }

        return new EntityChanges($scalar, $lang);
    }

    /**
     * The ObjectModel only purifies and runs isCleanHtml, which let encoded javascript: links and
     * iframe srcdoc through when PS_USE_HTMLPURIFIER is off.
     *
     * @param array<int, string> $values
     */
    private static function assertNoScriptUrl(array $values, string $argument): void
    {
        foreach ($values as $html) {
            if (ScriptUrl::htmlHasScriptUrl($html)) {
                throw new InvalidArgumentsException(
                    sprintf('Argument "%s" holds a javascript: link or an iframe srcdoc.', $argument),
                    'Remove the script links and srcdoc attributes from the HTML. Nothing was saved.',
                    [$argument => 'unsafe HTML']
                );
            }
        }
    }
}
