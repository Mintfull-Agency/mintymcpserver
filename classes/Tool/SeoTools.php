<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Seo\AiCrawlers;
use Mintfull\MintyMcpServer\Seo\LlmsTxt;
use Mintfull\MintyMcpServer\Seo\MetaPageWriter;
use Mintfull\MintyMcpServer\Seo\RobotsGenerator;
use Mintfull\MintyMcpServer\Seo\RobotsTxt;
use Mintfull\MintyMcpServer\Seo\RootFiles;
use Mintfull\MintyMcpServer\Seo\SeoLinks;
use Mintfull\MintyMcpServer\Seo\SeoRepository;
use Mintfull\MintyMcpServer\Seo\StorePolicies;
use Mintfull\MintyMcpServer\Seo\TextChecks;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * The shop-wide SEO settings, its own pages (Shop Parameters > Traffic & SEO), the files at the
 * root that crawlers read (robots.txt, llms.txt) and what AI crawlers may fetch.
 *
 * robots.txt and llms.txt sit at the root of the installation: on a multistore installation
 * every shop shares them, so writing them needs all_shops and an employee of every shop.
 */
final class SeoTools implements ToolProviderInterface, PromptProviderInterface
{
    private const META_FIELDS = ['meta_title' => 'title', 'meta_description' => 'description', 'link_rewrite' => 'url_rewrite'];
    private const META_SIZES = ['title' => 128, 'description' => 255, 'url_rewrite' => 255];
    private const ROUTES = ['product_rule', 'category_rule', 'manufacturer_rule', 'supplier_rule', 'cms_rule', 'cms_category_rule', 'module'];
    private const CANONICAL = [0 => 'none', 1 => '302', 2 => '301'];
    private const PLURALS = ['home' => 'home', 'product' => 'products', 'category' => 'categories'];
    private const SHARED_FILE_HELP = 'The file is at the root of the PrestaShop installation: on a multistore installation every shop shares it, '
        . 'so the call is refused unless all_shops is true (tell the user first) and your employee account manages every shop.';
    private const LLMS_NOTE = 'llms.txt is a proposed convention (llmstxt.org): no crawler or assistant is bound to read it. Only what the shop holds is written.';

    public function __construct(
        private readonly SeoRepository $repository,
        private readonly RootFiles $files,
        private readonly MetaPageWriter $metaWriter,
        private readonly RobotsGenerator $robots,
        private readonly SeoLinks $links,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(
            new SeoRepository($db),
            new RootFiles(_PS_ROOT_DIR_),
            new MetaPageWriter(),
            new RobotsGenerator(),
            new SeoLinks(),
            new LanguageResolver(),
            $logger
        );
    }

    public function getTools(): array
    {
        $language = Schema::language();
        $allShops = Schema::boolean('Multistore installation: allow the change of the file every shop shares (default false).');

        return [
            new ToolDefinition(
                'seo_get_settings',
                'SEO: read the settings',
                'SEO and URL settings of this shop (friendly URLs, accented URLs, canonical redirection, HTTPS, language prefix, URL patterns), '
                . 'its domains and languages, whether it has a robots.txt, an llms.txt and a sitemap module, and warnings on what costs rankings. '
                . 'Start any SEO work here. Changing these settings stays in the back office (Shop Parameters > Traffic & SEO): a wrong one breaks every URL.',
                [],
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->settings($ctx)
            ),
            new ToolDefinition(
                'seo_list_meta_pages',
                'SEO: list the shop pages',
                'The shop\'s own pages (home, contact, new products, best sales, search...) of Shop Parameters > Traffic & SEO, with their meta title, '
                . 'meta description, rewritten URL and address in one language. Pages that are not configurable (product, category, CMS templates) '
                . 'take their texts from each item: use the catalog and CMS tools for those.',
                ['language' => $language],
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listMetaPages($args, $ctx)
            ),
            new ToolDefinition(
                'seo_update_meta_page',
                'SEO: edit a shop page',
                'Change the meta title, meta description or rewritten URL of one configurable page of seo_list_meta_pages, on this shop only '
                . '(the other shops keep theirs). Each field is a string for the given language, or an object keyed by language ISO code. '
                . 'Only the values that differ are written; the previous ones are returned. Show the user the new texts and wait for their go first; '
                . 'a new rewritten URL breaks the old address of the page, say so.',
                [
                    'page_id' => Schema::id('id_meta of the page (see seo_list_meta_pages).'),
                    'language' => Schema::string('Language ISO code of the string values (e.g. "fr"). Defaults to the shop default language.'),
                    'meta_title' => Schema::translatable('Page title in search results, 128 characters at most (cut past 70 in results).'),
                    'meta_description' => Schema::translatable('Meta description, 255 characters at most (cut past 160 in results).'),
                    'link_rewrite' => Schema::translatable('Rewritten URL, e.g. "contact-us". The home page has none.'),
                ],
                ['page_id'],
                Capability::SEO_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateMetaPage($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'seo_get_robots_txt',
                'SEO: read robots.txt',
                'The shop\'s robots.txt as it is, its groups of rules and sitemap lines, and warnings: a group blocking the whole site, '
                . 'product or category pages blocked for search engines, no sitemap line, no file. For AI crawlers, use seo_check_ai_crawler_access.',
                [],
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getRobots($ctx)
            ),
            new ToolDefinition(
                'seo_generate_robots_txt',
                'SEO: regenerate robots.txt',
                'Write robots.txt again with the PrestaShop generator (the "Generate robots.txt file" button of Shop Parameters > Traffic & SEO), '
                . 'modules adding their lines as usual. The file is replaced whole: any line added by hand is lost. Always run it first with dry_run '
                . 'true (default): it returns the current file and the rules the generator writes; show them to the user and wait for their go. '
                . self::SHARED_FILE_HELP,
                [
                    'dry_run' => Schema::boolean('true (default): report only, nothing is written.', true),
                    'all_shops' => $allShops,
                ],
                [],
                Capability::SEO_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->generateRobots($args, $ctx),
                readOnly: false,
                destructive: true
            ),
            new ToolDefinition(
                'seo_get_llms_txt',
                'SEO: read llms.txt',
                'The shop\'s llms.txt (a Markdown summary some AI tools read at the root of a site), whether this module wrote it, and warnings. '
                . 'To write one, use seo_generate_llms_txt.',
                [],
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getLlms($ctx)
            ),
            new ToolDefinition(
                'seo_generate_llms_txt',
                'SEO: write llms.txt',
                'Write an llms.txt from the shop\'s own data: its name, a summary, its main categories, its policy pages and its contact page, '
                . 'in one language. Nothing is invented: write the summary with the user. Always run it first with dry_run true (default) and show '
                . 'the user the proposed content; wait for their go. A file this module did not write is only replaced with overwrite true, '
                . 'once the user agrees. ' . self::SHARED_FILE_HELP,
                [
                    'language' => Schema::string('Language ISO code of the file and its links. Defaults to the shop default language.'),
                    'summary' => Schema::string(sprintf('Paragraph describing the shop, %d characters at most. Defaults to the meta description of the home page.', LlmsTxt::SUMMARY_MAX)),
                    'max_categories' => Schema::integer('Main categories listed (first ones under Home, in their order), 0-100, default 20.', 0, 100),
                    'overwrite' => Schema::boolean('Replace an llms.txt this module did not write (default false).'),
                    'dry_run' => Schema::boolean('true (default): return the proposed content, nothing is written.', true),
                    'all_shops' => $allShops,
                ],
                [],
                Capability::SEO_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->generateLlms($args, $ctx),
                readOnly: false,
                destructive: true
            ),
            new ToolDefinition(
                'seo_check_ai_crawler_access',
                'SEO: check AI crawler access',
                'Whether the main AI crawlers (GPTBot, OAI-SearchBot, ChatGPT-User, ClaudeBot, Claude-User, PerplexityBot, Google-Extended, '
                . 'Applebot-Extended, CCBot...) may fetch the home page, a product page and a category page according to the shop\'s robots.txt, '
                . 'with the rule that decides. Reports only: opening the shop to a crawler is the merchant\'s choice.',
                [],
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->crawlerAccess($ctx)
            ),
        ];
    }

    public function getPrompts(): array
    {
        return [
            new PromptDefinition(
                'seo_audit',
                'SEO: audit and improve',
                'Find what holds the shop back in search results, fix it with your approval, and check the public pages afterwards.',
                [['name' => 'focus', 'description' => 'products, categories, pages, brands or the whole shop', 'required' => false]],
                [Capability::SEO_READ, Capability::PRODUCTS_READ, Capability::CMS_READ],
                fn (array $arguments, AuthContext $ctx): string => self::seoPrompt(
                    (string) \Configuration::get('PS_SHOP_NAME', null, null, $ctx->idShop),
                    $arguments['focus'] ?? ''
                )
            ),
            new PromptDefinition(
                'seo_aeo_audit',
                'SEO: get recommended by AI assistants',
                'Check that answer engines and AI assistants can read the shop and trust its product data, and fix what they would miss.',
                [['name' => 'product', 'description' => 'Name, reference or EAN of a product to start from', 'required' => false]],
                [Capability::SEO_READ, Capability::PRODUCTS_READ, Capability::CMS_READ],
                fn (array $arguments, AuthContext $ctx): string => self::aeoPrompt(
                    (string) \Configuration::get('PS_SHOP_NAME', null, null, $ctx->idShop),
                    $arguments['product'] ?? ''
                )
            ),
        ];
    }

    public static function seoPrompt(string $shopName, string $focus): string
    {
        $text = sprintf("Audit the SEO of the shop \"%s\" and help me fix it.\n\n", $shopName);
        if ('' !== trim($focus)) {
            $text .= 'FOCUS: ' . trim($focus) . "\n\n";
        }

        return $text . "STEPS\n"
            . "1. Read seo_get_settings and tell me the warnings first: they cost rankings on every page.\n"
            . "2. Run the audits that match the focus (seo_audit_products, seo_audit_categories, seo_audit_cms_pages, seo_audit_brands, seo_list_meta_pages) and sort what you found by its effect on sales: products that sell, or should, first.\n"
            . "3. Propose every new title or description to me, in each language of the shop, before writing anything. Never invent a fact about a product: ask me.\n"
            . "4. Write only what I approved, with the catalog, CMS and SEO tools, dry run first where they offer one. Before changing the URL of a live page, tell me the old one stops working.\n"
            . "5. Check robots.txt (seo_get_robots_txt) and the sitemap (seo_audit_sitemap).\n"
            . "6. After a change, check the public page with seo_audit_page: a value in the database does not prove what the theme prints.\n";
    }

    public static function aeoPrompt(string $shopName, string $product): string
    {
        $text = sprintf("Check that AI assistants and answer engines can read the shop \"%s\" and trust its product data.\n\n", $shopName);
        if ('' !== trim($product)) {
            $text .= 'START WITH THE PRODUCT: ' . trim($product) . "\n\n";
        }

        return $text . "RULES\n"
            . "- No tool can guarantee that an assistant cites the shop: never promise it.\n"
            . "- Fix the data itself (brand, GTIN, MPN, features, description) with the catalog tools rather than adding text for robots.\n"
            . "- Never invent a fact, a review or a figure about a product: ask me.\n\n"
            . "STEPS\n"
            . "1. Run seo_check_ai_crawler_access and seo_audit_store_policies, and tell me what keeps assistants out or makes the shop look less trustworthy.\n"
            . "2. Run seo_audit_product_completeness and list the least complete products that sell; propose what to fill, then write it after my go.\n"
            . "3. Check a product page with seo_audit_product_schema: the price and availability printed must match the shop.\n"
            . "4. Read seo_get_llms_txt; if I want one, prepare it with seo_generate_llms_txt (dry run first) and a summary we write together.\n";
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $config = static fn (string $key): mixed => \Configuration::get($key, null, null, $idShop);
        $urls = $this->repository->shopUrls($idShop);
        $routes = [];
        $defaults = \Dispatcher::getInstance()->default_routes;
        foreach (self::ROUTES as $route) {
            $custom = (string) $config('PS_ROUTE_' . $route);
            $routes[$route] = ['pattern' => '' !== $custom ? $custom : ($defaults[$route]['rule'] ?? null), 'customized' => '' !== $custom];
        }
        $defaultLang = (int) $config('PS_LANG_DEFAULT');
        $languages = $this->languages->languages($idShop);
        $sitemap = $this->repository->moduleActive('gsitemap', $idShop);
        $settings = [
            'friendly_urls' => (bool) $config('PS_REWRITING_SETTINGS'),
            'accented_urls' => (bool) $config('PS_ALLOW_ACCENTED_CHARS_URL'),
            'default_language_url_prefix' => (bool) $config('PS_DEFAULT_LANGUAGE_URL_PREFIX'),
            'canonical_redirect' => self::CANONICAL[(int) $config('PS_CANONICAL_REDIRECT')] ?? 'none',
            'disable_apache_multiviews' => (bool) $config('PS_HTACCESS_DISABLE_MULTIVIEWS'),
            'disable_apache_mod_security' => (bool) $config('PS_HTACCESS_DISABLE_MODSEC'),
            'https' => (bool) $config('PS_SSL_ENABLED'),
            'product_attributes_in_title' => (bool) $config('PS_PRODUCT_ATTRIBUTES_IN_TITLE'),
            'domains' => $urls,
            'routes' => $routes,
            'languages' => array_map(static fn (array $language): array => [
                'iso_code' => $language['iso_code'],
                'name' => $language['name'],
                'default' => $language['id_lang'] === $defaultLang,
            ], $languages),
            'robots_txt_present' => null !== $this->files->read(RootFiles::ROBOTS),
            'llms_txt_present' => null !== $this->files->read(RootFiles::LLMS),
            'sitemap_module' => ['installed' => null !== $sitemap, 'active' => true === $sitemap],
        ];
        $warnings = [];
        if (!$settings['friendly_urls']) {
            $warnings[] = ['code' => 'friendly_urls_off', 'why' => 'Friendly URLs are off: addresses like index.php?id_product=12 rank poorly.'];
        }
        if ('none' === $settings['canonical_redirect']) {
            $warnings[] = ['code' => 'no_canonical_redirect', 'why' => 'Without canonical redirection, a page answers under several addresses (duplicate content).'];
        }
        if (!$settings['https']) {
            $warnings[] = ['code' => 'not_https', 'why' => 'The shop is not served in HTTPS: browsers flag it and search engines favour HTTPS.'];
        }
        if (!$settings['robots_txt_present']) {
            $warnings[] = ['code' => 'no_robots_txt', 'why' => 'No robots.txt: crawlers waste their time on carts, searches and filters. Generate it with seo_generate_robots_txt.'];
        }
        if (true !== $sitemap) {
            $warnings[] = ['code' => 'no_sitemap_module', 'why' => 'The Google sitemap module (gsitemap) is not active on this shop: search engines find new pages later.'];
        }
        if ([] !== $urls && '/' !== $urls[0]['physical_uri']) {
            $warnings[] = ['code' => 'not_at_domain_root', 'why' => 'The shop is in a folder: crawlers only read robots.txt and llms.txt at the root of the domain.'];
        }

        return $settings + ['warnings' => $warnings];
    }

    /**
     * @return array<string, mixed>
     */
    private function listMetaPages(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
        $pages = array_map(fn (array $page): array => [
            'page_id' => $page['id_meta'],
            'page' => $page['page'],
            'configurable' => $page['configurable'],
            'meta_title' => $page['title'],
            'meta_description' => $page['description'],
            'link_rewrite' => $page['url_rewrite'],
            'url' => $page['configurable'] ? $this->pageUrl($page['page'], $idLang, $ctx->idShop) : null,
        ], $this->repository->metaPages($ctx->idShop, $idLang));

        return ['pages' => $pages, 'count' => count($pages), 'language' => $this->languages->isoCode($idLang, $ctx->idShop)];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateMetaPage(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idMeta = $args->requireInt('page_id', 1);
        if (!$args->has('meta_title') && !$args->has('meta_description') && !$args->has('link_rewrite')) {
            throw new InvalidArgumentsException('Nothing to change: give meta_title, meta_description or link_rewrite.');
        }
        $page = $this->repository->metaPage($idMeta);
        if (null === $page) {
            throw new NotFoundException(sprintf('No shop page has the id %d.', $idMeta), 'Find the page_id with seo_list_meta_pages.');
        }
        if (!$page['configurable']) {
            throw new InvalidArgumentsException(
                sprintf('The page "%s" takes its texts from each product, category or CMS page: it has none of its own.', $page['page']),
                'Use the catalog or CMS tools to change the texts of those items.'
            );
        }
        $idLang = $this->languages->resolveIdLang($args->string('language'), $idShop, $ctx->idLang);
        $defaultLang = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
        $current = $this->repository->metaPageTexts($idMeta, $idShop);

        $texts = [];
        $changes = [];
        foreach (self::META_FIELDS as $field => $column) {
            if (!$args->has($field)) {
                continue;
            }
            $raw = $args->raw($field);
            $values = is_string($raw) ? [$idLang => $raw] : $this->languages->toLangValues($raw, $field, $idShop, $defaultLang, false);
            foreach ($values as $lang => $value) {
                $value = trim($value);
                $this->assertMetaValue($field, $column, $value, $lang, $defaultLang, $page['page'], $idMeta, $idShop);
                $old = $current[$lang][$column] ?? '';
                if ($value === $old) {
                    continue;
                }
                $texts[$lang][$column] = $value;
                $changes[] = ['field' => $field, 'language' => $this->languages->isoCode($lang, $idShop), 'old' => $old, 'new' => $value];
            }
        }
        if ([] === $changes) {
            return ['changed' => false, 'page_id' => $idMeta, 'reason' => 'Every value given is already the one of the page.'];
        }
        ShopAuthority::assertManagesAll([$idShop], $ctx->employee, 'shop page');
        $htaccessWritten = $this->metaWriter->update($idMeta, $idShop, $texts);
        $this->logger->info(sprintf('Shop page %d (%s) texts changed: %s', $idMeta, $page['page'], implode(', ', array_map(
            static fn (array $change): string => $change['field'] . ' (' . $change['language'] . ')',
            $changes
        ))), ['id_shop' => $idShop, 'id_employee' => (int) $ctx->employee->id, 'id_meta' => $idMeta]);

        $notes = [];
        foreach ($texts as $lang => $columns) {
            foreach (TextChecks::lengthAdvice($columns['title'] ?? null, $columns['description'] ?? null) as $advice) {
                $notes[] = $this->languages->isoCode($lang, $idShop) . ': ' . $advice;
            }
            if (isset($columns['url_rewrite'])) {
                $notes[] = sprintf('%s: the address changed, the old one (%s) no longer works. Suggest a redirection to the user.', $this->languages->isoCode($lang, $idShop), $current[$lang]['url_rewrite'] ?? '');
            }
        }
        if (!$htaccessWritten) {
            $notes[] = 'The texts are saved, but PrestaShop could not rewrite the .htaccess file it regenerates after each change (Apache only; '
                . 'harmless on nginx). Ask the host to check that .htaccess is writable by the web server.';
        }

        return ['changed' => true, 'page_id' => $idMeta, 'page' => $page['page'], 'changes' => $changes, 'notes' => $notes];
    }

    private function assertMetaValue(string $field, string $column, string $value, int $idLang, int $defaultLang, string $page, int $idMeta, int $idShop): void
    {
        if (mb_strlen($value) > self::META_SIZES[$column]) {
            throw new InvalidArgumentsException(sprintf('%s cannot exceed %d characters.', $field, self::META_SIZES[$column]), null, [$field => 'too long']);
        }
        if ('url_rewrite' !== $column) {
            return;
        }
        if ('index' === $page && '' !== $value) {
            throw new InvalidArgumentsException('The home page has no rewritten URL.', 'Leave link_rewrite out for the home page.');
        }
        if ('index' !== $page && '' === $value && $idLang === $defaultLang) {
            throw new InvalidArgumentsException('The rewritten URL cannot be empty in the shop default language.', null, ['link_rewrite' => 'required in the default language']);
        }
        if ('' !== $value) {
            $owner = $this->repository->metaUrlRewriteOwner($value, $idLang, $idShop, $idMeta);
            if (null !== $owner) {
                throw new ConflictException(
                    sprintf('The rewritten URL "%s" is already the one of the page "%s" in this language.', $value, $owner),
                    'Pick another link_rewrite: two pages cannot share an address.'
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getRobots(AuthContext $ctx): array
    {
        $file = $this->files->read(RootFiles::ROBOTS);
        $warnings = $this->rootWarnings($ctx->idShop);
        if (null === $file) {
            return [
                'present' => false, 'content' => null, 'size' => null, 'last_modified' => null, 'groups' => [], 'sitemaps' => [],
                'warnings' => array_merge([['code' => 'no_robots_txt', 'why' => 'The shop has no robots.txt: generate it with seo_generate_robots_txt.']], $warnings),
            ];
        }
        $robots = RobotsTxt::parse($file['content']);
        foreach ($robots->groups as $group) {
            if (RobotsTxt::blocksAll($group)) {
                $warnings[] = ['code' => 'disallow_all', 'user_agents' => $group['user_agents'], 'why' => 'This group blocks the whole site for these crawlers.'];
            }
        }
        foreach ($this->samplePaths($ctx) as $type => $path) {
            if ('home' === $type) {
                continue;
            }
            $decision = $robots->decide('Googlebot', $path);
            if (!$decision['allowed']) {
                $warnings[] = ['code' => 'blocks_' . self::PLURALS[$type], 'rule' => $decision['rule'], 'url' => $path, 'why' => sprintf('Search engines cannot crawl %s pages.', $type)];
            }
        }
        if ([] === $robots->sitemaps) {
            $warnings[] = ['code' => 'no_sitemap', 'why' => 'No Sitemap line: search engines are not told where the sitemap is.'];
        }
        if ($file['truncated']) {
            $warnings[] = ['code' => 'too_large', 'why' => sprintf('The file is over %d KB: crawlers ignore the rest.', intdiv(RootFiles::MAX_BYTES, 1000))];
        }

        return [
            'present' => true,
            'content' => $file['content'],
            'size' => $file['size'],
            'last_modified' => $file['last_modified'],
            'groups' => $robots->groups,
            'sitemaps' => $robots->sitemaps,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function generateRobots(Args $args, AuthContext $ctx): array
    {
        $dryRun = (bool) $args->bool('dry_run', true);
        $allShops = (bool) $args->bool('all_shops', false);
        if (defined('_PS_MODE_DEMO_') && constant('_PS_MODE_DEMO_')) {
            throw new ForbiddenException('The shop is in demo mode: robots.txt cannot be written.');
        }
        $shops = $this->guardSharedFile(RootFiles::ROBOTS, $ctx, $allShops, !$dryRun);
        $previous = $this->files->read(RootFiles::ROBOTS);
        $report = [
            'dry_run' => $dryRun,
            'previous_content' => $previous['content'] ?? null,
            'shops_sharing_the_file' => $shops,
            'writable' => $this->files->isWritable(RootFiles::ROBOTS),
        ];
        if ($dryRun) {
            return $report + [
                'generator_rules' => $this->robots->rules(),
                'note' => 'The generator writes these rules for every shop folder, then the Sitemap line of this shop, and modules may add lines. '
                    . 'Any line added by hand to the current file is lost: compare with previous_content and tell the user.',
            ];
        }
        if (!$this->robots->generate()) {
            throw new ToolException('robots.txt could not be written: the web server has no write access to it.', 'Ask the host to make the PrestaShop root writable, then call again.');
        }
        $new = $this->files->read(RootFiles::ROBOTS);
        $this->logger->info('robots.txt regenerated', ['id_shop' => $ctx->idShop, 'id_employee' => (int) $ctx->employee->id, 'all_shops' => $allShops]);

        return $report + ['written' => true, 'changed' => ($previous['content'] ?? null) !== ($new['content'] ?? null), 'content' => $new['content'] ?? null];
    }

    /**
     * @return array<string, mixed>
     */
    private function getLlms(AuthContext $ctx): array
    {
        $file = $this->files->read(RootFiles::LLMS);
        $warnings = $this->rootWarnings($ctx->idShop);
        $base = ['url' => $this->rootUrl($ctx->idShop, RootFiles::LLMS), 'note' => self::LLMS_NOTE . ' On a multistore installation, every shop shares the file.'];
        if (null === $file) {
            return ['present' => false, 'content' => null, 'size' => null, 'last_modified' => null, 'written_by_module' => null]
                + $base + ['warnings' => array_merge([['code' => 'no_llms_txt', 'why' => 'The shop has no llms.txt.']], $warnings)];
        }
        if ($file['truncated']) {
            $warnings[] = ['code' => 'too_large', 'why' => 'The file is over 500 KB.'];
        }
        if (1 !== preg_match('/^# \S/m', $file['content'])) {
            $warnings[] = ['code' => 'not_markdown', 'why' => 'No "# " title line: the proposed format starts with the site name as a Markdown title.'];
        }

        return [
            'present' => true,
            'content' => $file['content'],
            'size' => $file['size'],
            'last_modified' => $file['last_modified'],
            'written_by_module' => LlmsTxt::isOurs($file['content']),
        ] + $base + ['warnings' => $warnings];
    }

    /**
     * @return array<string, mixed>
     */
    private function generateLlms(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idLang = $this->languages->resolveIdLang($args->string('language'), $idShop, $ctx->idLang);
        $summary = $args->string('summary', null, LlmsTxt::SUMMARY_MAX);
        $maxCategories = (int) $args->int('max_categories', 20, 0, 100);
        $overwrite = (bool) $args->bool('overwrite', false);
        $dryRun = (bool) $args->bool('dry_run', true);
        $allShops = (bool) $args->bool('all_shops', false);
        // A dry run on a root the web server cannot write still gives the content to upload by hand.
        $shops = $this->guardSharedFile(RootFiles::LLMS, $ctx, $allShops, !$dryRun);

        if (null === $summary) {
            foreach ($this->repository->metaPages($idShop, $idLang) as $page) {
                if ('index' === $page['page']) {
                    $summary = $page['description'];
                }
            }
        }
        $categories = $maxCategories > 0 ? array_map(fn (array $category): array => [
            'name' => $category['name'],
            'url' => $this->links->category($category['id'], $idLang, $idShop),
        ], $this->repository->mainCategories($idShop, $idLang, $maxCategories)) : [];
        $policies = [];
        $notIndexable = [];
        $pages = $this->repository->cmsSeoRows($idShop, $idLang);
        $matches = StorePolicies::match(array_map(static fn (array $page): array => [
            'id' => $page['id'], 'title' => $page['title'], 'link_rewrite' => $page['link_rewrite'], 'words' => 0,
            'active' => $page['active'], 'indexation' => $page['indexation'],
        ], $pages), (int) \Configuration::get('PS_CONDITIONS_CMS_ID', null, null, $idShop), $this->repository->cmsRoles());
        foreach ($matches as $match) {
            $page = $match['page'];
            if (null === $page || !$page['active'] || isset($policies[$page['id']])) {
                continue;
            }
            $policies[$page['id']] = ['title' => $page['title'], 'url' => $this->links->cms($page['id'], $page['link_rewrite'], $idLang, $idShop)];
            if (!$page['indexation']) {
                $notIndexable[] = $page['title'];
            }
        }
        $content = LlmsTxt::build(
            (string) \Configuration::get('PS_SHOP_NAME', null, null, $idShop),
            (string) $summary,
            $categories,
            array_values($policies),
            $this->pageUrl('contact', $idLang, $idShop),
            $this->links->home($idLang, $idShop)
        );

        $previous = $this->files->read(RootFiles::LLMS);
        $handWritten = null !== $previous && !LlmsTxt::isOurs($previous['content']);
        $warnings = $this->rootWarnings($idShop);
        if (count($shops) > 1) {
            $warnings[] = ['code' => 'shared_by_shops', 'why' => sprintf('One file for the %d shops of the installation: it describes this shop only.', count($shops))];
        }
        $writable = $this->files->isWritable(RootFiles::LLMS);
        if (!$writable) {
            $warnings[] = ['code' => 'not_writable', 'why' => 'The web server cannot write llms.txt at the shop root: the host has to upload this content by hand.'];
        }
        if ([] !== $notIndexable) {
            $warnings[] = ['code' => 'pages_not_indexable', 'why' => 'Listed pages not open to search engines: ' . implode(', ', $notIndexable) . '.'];
        }
        $report = [
            'dry_run' => $dryRun,
            'content' => $content,
            'previous_content' => $previous['content'] ?? null,
            'changed' => ($previous['content'] ?? null) !== $content,
            'url' => $this->rootUrl($idShop, RootFiles::LLMS),
            'language' => $this->languages->isoCode($idLang, $idShop),
            'writable' => $writable,
            'warnings' => $warnings,
            'note' => self::LLMS_NOTE,
        ];
        if ($handWritten && !$overwrite) {
            if ($dryRun) {
                return $report + ['overwrite_needed' => true];
            }
            throw new ConflictException(
                'The current llms.txt was not written by this module: replacing it loses it. Nothing was written.',
                'Show the user the current file (seo_get_llms_txt), and call again with overwrite true if they agree.'
            );
        }
        if ($dryRun || !$report['changed']) {
            return $report + ['written' => false];
        }
        $this->files->write(RootFiles::LLMS, $content);
        $this->logger->info('llms.txt written', ['id_shop' => $idShop, 'id_employee' => (int) $ctx->employee->id, 'id_lang' => $idLang, 'overwrite' => $overwrite]);

        return $report + ['written' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function crawlerAccess(AuthContext $ctx): array
    {
        $file = $this->files->read(RootFiles::ROBOTS);
        $robots = RobotsTxt::parse($file['content'] ?? '');
        $paths = $this->samplePaths($ctx);
        $crawlers = [];
        $warnings = null === $file ? [['code' => 'no_robots_txt', 'why' => 'No robots.txt: every crawler may fetch everything.']] : [];
        foreach (AiCrawlers::LIST as $token => $purpose) {
            $pages = [];
            $blocked = 0;
            $group = null;
            foreach ($paths as $type => $path) {
                $decision = $robots->decide($token, $path);
                $group = $decision['group'];
                $pages[] = ['type' => $type, 'path' => $path, 'allowed' => $decision['allowed'], 'rule' => $decision['rule']];
                if (!$decision['allowed']) {
                    ++$blocked;
                    if ('home' !== $type) {
                        $warnings[] = ['code' => 'blocks_' . self::PLURALS[$type], 'crawler' => $token, 'why' => sprintf('%s cannot fetch %s pages.', $token, $type)];
                    }
                }
            }
            if ($blocked === count($paths)) {
                $warnings[] = ['code' => 'blocked_everywhere', 'crawler' => $token, 'why' => sprintf('%s is refused on every page checked.', $token)];
            }
            $crawlers[] = ['name' => $token, 'purpose' => $purpose, 'group' => $group, 'pages' => $pages];
        }

        return [
            'robots_txt_present' => null !== $file,
            'crawlers' => $crawlers,
            'warnings' => array_merge($warnings, $this->rootWarnings($ctx->idShop)),
            'note' => 'Only robots.txt is read here: a page may still say noindex in its HTML (see seo_audit_page).',
        ];
    }

    /**
     * Paths (with query) of the home page, a product and a category of the shop, in its default language.
     *
     * @return array<string, string>
     */
    private function samplePaths(AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idLang = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop) ?: $ctx->idLang;
        $paths = ['home' => self::path($this->links->home($idLang, $idShop))];
        $product = $this->repository->sampleProductId($idShop);
        if (null !== $product) {
            $paths['product'] = self::path($this->links->product($product, $idLang, $idShop));
        }
        $category = $this->repository->sampleCategoryId($idShop);
        if (null !== $category) {
            $paths['category'] = self::path($this->links->category($category, $idLang, $idShop));
        }

        return $paths;
    }

    /**
     * Refuses to write a file shared by every shop of a multistore installation, unless all_shops
     * and an employee who manages them all; refuses a file the web server cannot write when it
     * is about to be written.
     *
     * @return list<int> the shops sharing the file
     */
    private function guardSharedFile(string $name, AuthContext $ctx, bool $allShops, bool $mustWrite): array
    {
        $shops = $this->repository->allShopIds();
        if (count($shops) > 1 && !$allShops) {
            throw new ConflictException(
                sprintf('%s is one file for the %d shops of this installation: changing it changes it for all of them.', $name, count($shops)),
                'Tell the user, then call again with all_shops true if they agree.'
            );
        }
        ShopAuthority::assertManagesAll($shops, $ctx->employee, $name . ' file');
        if ($mustWrite && !$this->files->isWritable($name)) {
            throw new ToolException(
                sprintf('%s cannot be written: the web server has no write access to it or to the shop root.', $name),
                'Ask the host to make the PrestaShop root writable, or upload the file by hand.'
            );
        }

        return $shops;
    }

    /**
     * @return list<array{code: string, why: string}>
     */
    private function rootWarnings(int $idShop): array
    {
        foreach ($this->repository->shopUrls($idShop) as $url) {
            if ($url['main'] && '/' !== $url['physical_uri']) {
                return [['code' => 'not_at_domain_root', 'why' => sprintf('The shop is in the folder %s: crawlers only read these files at the root of the domain.', $url['physical_uri'])]];
            }
        }

        return [];
    }

    private function rootUrl(int $idShop, string $name): ?string
    {
        foreach ($this->repository->shopUrls($idShop) as $url) {
            if ($url['main']) {
                return 'https://' . $url['domain_ssl'] . '/' . $name;
            }
        }

        return null;
    }

    private function pageUrl(string $page, int $idLang, int $idShop): ?string
    {
        try {
            return $this->links->page($page, $idLang, $idShop);
        } catch (\Throwable $e) {
            $this->logger->warning('Address of shop page "' . $page . '" not built: ' . $e->getMessage(), ['id_shop' => $idShop]);

            return null;
        }
    }

    private static function path(string $url): string
    {
        $parts = parse_url($url);
        $path = is_array($parts) ? ($parts['path'] ?? '/') : '/';

        return $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
