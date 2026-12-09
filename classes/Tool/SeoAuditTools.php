<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Seo\ProductCompleteness;
use Mintfull\MintyMcpServer\Seo\SeoAuditService;
use Mintfull\MintyMcpServer\Seo\SeoLinks;
use Mintfull\MintyMcpServer\Seo\SeoRepository;
use Mintfull\MintyMcpServer\Seo\StorePolicies;
use Mintfull\MintyMcpServer\Seo\TextChecks;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Audits of what the shop stores for search and answer engines: the SEO fields of products,
 * categories, CMS pages and brands, product completeness, and the policy pages. Read only.
 */
final class SeoAuditTools implements ToolProviderInterface
{
    private const LIMITS = 'Limits: meta title over 70 characters, meta description under 70 or over 160, '
        . 'product and CMS text under 150 words, category and brand description under 50 words (tags removed). ';
    private const PAGING = 'One entry per item and language with at least one issue, paginated; "counts" and "total" cover everything audited. ';

    public function __construct(
        private readonly SeoAuditService $audits,
        private readonly SeoRepository $repository,
        private readonly SeoLinks $links,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $repository = new SeoRepository($db);

        return new self(new SeoAuditService($repository), $repository, new SeoLinks(), new LanguageResolver());
    }

    public function getTools(): array
    {
        $languages = Schema::string('Language ISO code to audit (e.g. "fr"). Every language of the shop when omitted.');
        $active = Schema::boolean('true (default): displayed items only; false: hidden ones only.');

        return [
            new ToolDefinition(
                'seo_audit_products',
                'SEO: audit products',
                'Products of this shop whose search engine fields have a problem, per language: meta title or description missing, too long, '
                . 'too short or shared with another product, URL shared, description missing or thin. A missing meta title falls back to the name. '
                . 'With active false, also disabled products whose page answers 404 or 410 (disabled_without_redirect, once per product): '
                . 'offer a 301 to their category or a replacement with product_update or catalog_update_products. '
                . self::LIMITS . self::PAGING . 'Fix them with catalog_update_product_texts, after the user approved the new texts.',
                ['language' => $languages, 'active' => $active, 'checks' => self::checksSchema(SeoAuditService::PRODUCT_CHECKS)] + Schema::pagination(),
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->products($args, $ctx),
                alsoRequires: [Capability::PRODUCTS_READ]
            ),
            new ToolDefinition(
                'seo_audit_categories',
                'SEO: audit categories',
                'Categories of this shop (root and home left out) whose search engine fields have a problem, per language, and displayed '
                . 'categories without any active product. ' . self::LIMITS . self::PAGING
                . 'Fix them with catalog_update_category_texts, after the user approved the new texts.',
                ['language' => $languages, 'active' => $active, 'checks' => self::checksSchema(SeoAuditService::CATEGORY_CHECKS)] + Schema::pagination(),
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->categories($args, $ctx),
                alsoRequires: [Capability::PRODUCTS_READ]
            ),
            new ToolDefinition(
                'seo_audit_cms_pages',
                'SEO: audit CMS pages',
                'CMS pages of this shop whose search engine fields have a problem, per language, shown or hidden: the title search engines '
                . 'read (SEO title, else the title), meta description, URL, content, and pages closed to indexing. ' . self::LIMITS . self::PAGING
                . 'Fix them with cms_update_page, after the user approved the new texts.',
                ['language' => $languages, 'checks' => self::checksSchema(SeoAuditService::CMS_CHECKS)] + Schema::pagination(),
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->cmsPages($args, $ctx),
                alsoRequires: [Capability::CMS_READ]
            ),
            new ToolDefinition(
                'seo_audit_brands',
                'SEO: audit brands',
                'Brands of this shop whose search engine fields or description have a problem, per language, those without a logo, '
                . 'and disabled brands still carried by products (their page is gone). ' . self::LIMITS . self::PAGING,
                ['language' => $languages, 'checks' => self::checksSchema(SeoAuditService::BRAND_CHECKS)] + Schema::pagination(),
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->brands($args, $ctx),
                alsoRequires: [Capability::BRANDS_READ]
            ),
            new ToolDefinition(
                'seo_audit_product_completeness',
                'SEO: score products for AI assistants',
                'Scores how complete each product of this shop is for an AI assistant answering a buyer (0-100), the least complete first, '
                . 'and names what is missing: brand, GTIN (EAN-13, UPC or ISBN), MPN, features (3 or more), images (2 or more), description '
                . '(150 words or more), price, availability. Fill the data itself with the catalog tools, never invented facts: ask the user.',
                [
                    'language' => Schema::string('Language ISO code of the names and descriptions. Defaults to the shop default language.'),
                    'active' => $active,
                    'max_score' => Schema::integer('Only products scoring at or under this (0-100).', 0, 100),
                ] + Schema::pagination(),
                [],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->completeness($args, $ctx)
            ),
            new ToolDefinition(
                'seo_audit_store_policies',
                'SEO: audit policy pages',
                'Checks that the pages buyers and answer engines look for before trusting a shop exist among its CMS pages, are displayed, '
                . 'indexable and hold real content: legal notice, terms and conditions, shipping, returns, privacy. Found by the terms setting '
                . '(Shop Parameters > Order settings), the legal roles of the CMS pages, then keywords of the URL and title (en, fr, es, de, it). '
                . 'Reports what exists: what a policy must say is the merchant\'s responsibility, never write legal text for them.',
                ['language' => Schema::string('Language ISO code of the pages. Defaults to the shop default language.')],
                [],
                Capability::CMS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->policies($args, $ctx)
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function products(Args $args, AuthContext $ctx): array
    {
        $languages = $this->auditedLanguages($args, $ctx);
        $active = (bool) $args->bool('active', true);
        $result = $this->audits->auditProducts(
            $ctx->idShop,
            $languages,
            $active,
            self::checks($args, SeoAuditService::PRODUCT_CHECKS),
            $args->limit(),
            $args->offset(),
            (string) \Configuration::get('PS_PRODUCT_REDIRECTION_DEFAULT', null, null, $ctx->idShop)
        );

        return self::answer('products', $result, $args, $languages) + ['active' => $active];
    }

    /**
     * @return array<string, mixed>
     */
    private function categories(Args $args, AuthContext $ctx): array
    {
        $languages = $this->auditedLanguages($args, $ctx);
        $active = (bool) $args->bool('active', true);
        $result = $this->audits->auditCategories($ctx->idShop, $languages, $active, self::checks($args, SeoAuditService::CATEGORY_CHECKS), $args->limit(), $args->offset());

        return self::answer('categories', $result, $args, $languages) + ['active' => $active];
    }

    /**
     * @return array<string, mixed>
     */
    private function cmsPages(Args $args, AuthContext $ctx): array
    {
        $languages = $this->auditedLanguages($args, $ctx);
        $result = $this->audits->auditCmsPages($ctx->idShop, $languages, self::checks($args, SeoAuditService::CMS_CHECKS), $args->limit(), $args->offset());

        return self::answer('pages', $result, $args, $languages);
    }

    /**
     * @return array<string, mixed>
     */
    private function brands(Args $args, AuthContext $ctx): array
    {
        $languages = $this->auditedLanguages($args, $ctx);
        $result = $this->audits->auditBrands($ctx->idShop, $languages, self::checks($args, SeoAuditService::BRAND_CHECKS), $args->limit(), $args->offset());

        return self::answer('brands', $result, $args, $languages);
    }

    /**
     * @return array<string, mixed>
     */
    private function completeness(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
        $active = (bool) $args->bool('active', true);
        $result = $this->audits->auditCompleteness($ctx->idShop, $idLang, $active, $args->int('max_score', null, 0, 100), $args->limit(), $args->offset());

        return [
            'products' => $result['entries'],
            'returned' => count($result['entries']),
            'total_count' => $result['total'],
            'offset' => $args->offset(),
            'products_audited' => $result['audited'],
            'average_score' => $result['average_score'],
            'criteria' => ProductCompleteness::CRITERIA,
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
            'active' => $active,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function policies(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idLang = $this->languages->resolveIdLang($args->string('language'), $idShop, $ctx->idLang);
        $pages = array_map(static fn (array $page): array => [
            'id' => $page['id'],
            'title' => $page['title'],
            'link_rewrite' => $page['link_rewrite'],
            'words' => TextChecks::words($page['content']),
            'active' => $page['active'],
            'indexation' => $page['indexation'],
        ], $this->repository->cmsSeoRows($idShop, $idLang));
        $termsPageId = (int) \Configuration::get('PS_CONDITIONS_CMS_ID', null, null, $idShop);
        $termsRequired = (bool) \Configuration::get('PS_CONDITIONS', null, null, $idShop);
        $matches = StorePolicies::match($pages, $termsPageId, $this->repository->cmsRoles());

        $result = [];
        $warnings = [];
        foreach ($matches as $type => $match) {
            $page = $match['page'];
            $result[] = [
                'type' => $type,
                'found' => $match['found'],
                'matched_by' => $match['matched_by'],
                'page_id' => $page['id'] ?? null,
                'title' => $page['title'] ?? null,
                'active' => $page['active'] ?? null,
                'indexation' => $page['indexation'] ?? null,
                'word_count' => $page['words'] ?? null,
                'url' => null === $page ? null : $this->links->cms($page['id'], $page['link_rewrite'], $idLang, $idShop),
            ] + ([] === $match['candidates'] ? [] : ['candidates' => $match['candidates']]);
            $warnings = array_merge($warnings, StorePolicies::warnings($type, $match));
        }
        if (!$termsRequired) {
            $warnings[] = ['code' => 'terms_not_required', 'type' => 'terms', 'why' => 'Buyers are not asked to accept the terms at checkout (Shop Parameters > Order settings).'];
        }
        if ($termsPageId > 0 && 'setting' !== $matches['terms']['matched_by']) {
            $warnings[] = ['code' => 'terms_page_missing', 'type' => 'terms', 'why' => sprintf('The terms page set in Order settings (%d) is not a CMS page of this shop.', $termsPageId)];
        }

        return [
            'language' => $this->languages->isoCode($idLang, $idShop),
            'pages' => $result,
            'checkout' => ['terms_required' => $termsRequired, 'terms_page_id' => $termsPageId > 0 ? $termsPageId : null],
            'warnings' => $warnings,
            'note' => 'Found by settings, roles and keywords only: check doubtful matches with cms_get_page. The legal content of these pages is the merchant\'s responsibility.',
        ];
    }

    /**
     * The languages to audit: the one given, or every language of the shop.
     *
     * @return array<int, string> ISO code by language id
     */
    private function auditedLanguages(Args $args, AuthContext $ctx): array
    {
        $iso = $args->string('language');
        if (null !== $iso && '' !== trim($iso)) {
            $idLang = $this->languages->resolveIdLang($iso, $ctx->idShop, $ctx->idLang);

            return [$idLang => $this->languages->isoCode($idLang, $ctx->idShop)];
        }
        $languages = [];
        foreach ($this->languages->languages($ctx->idShop) as $language) {
            $languages[$language['id_lang']] = $language['iso_code'];
        }

        return $languages;
    }

    /**
     * @param list<string> $allowed
     *
     * @return list<string>
     */
    public static function checks(Args $args, array $allowed): array
    {
        if (!$args->has('checks')) {
            return $allowed;
        }
        $checks = $args->raw('checks');
        if (!is_array($checks) || !array_is_list($checks) || [] === $checks) {
            throw new InvalidArgumentsException('Argument "checks" must be a non-empty list of check names.', 'Valid checks: ' . implode(', ', $allowed) . '.', ['checks' => 'must be a list']);
        }
        $unknown = array_diff(array_map('strval', array_filter($checks, 'is_scalar')), $allowed);
        if ([] !== $unknown || count(array_filter($checks, 'is_string')) !== count($checks)) {
            throw new InvalidArgumentsException(
                sprintf('Unknown checks: %s.', implode(', ', $unknown)),
                'Valid checks: ' . implode(', ', $allowed) . '.',
                ['checks' => 'unknown values']
            );
        }

        return array_values(array_unique($checks));
    }

    /**
     * @param array{entries: list<array<string, mixed>>, total: int, counts: array<string, int>} $result
     * @param array<int, string> $languages
     *
     * @return array<string, mixed>
     */
    private static function answer(string $key, array $result, Args $args, array $languages): array
    {
        return [
            $key => $result['entries'],
            'returned' => count($result['entries']),
            'total_count' => $result['total'],
            'offset' => $args->offset(),
            'counts' => $result['counts'],
            'languages' => array_values($languages),
        ];
    }

    /**
     * @param list<string> $checks
     *
     * @return array<string, mixed>
     */
    private static function checksSchema(array $checks): array
    {
        return [
            'type' => 'array',
            'items' => ['type' => 'string', 'enum' => $checks],
            'description' => 'Only these checks (all by default).',
        ];
    }
}
