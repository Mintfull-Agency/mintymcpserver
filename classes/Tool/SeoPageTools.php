<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Seo\Fetch\CurlPageClient;
use Mintfull\MintyMcpServer\Seo\Fetch\FetchResult;
use Mintfull\MintyMcpServer\Seo\Fetch\ShopFetcher;
use Mintfull\MintyMcpServer\Seo\Fetch\ShopFetcherFactory;
use Mintfull\MintyMcpServer\Seo\PageAnalyzer;
use Mintfull\MintyMcpServer\Seo\ProductOffer;
use Mintfull\MintyMcpServer\Seo\RobotsTxt;
use Mintfull\MintyMcpServer\Seo\RootFiles;
use Mintfull\MintyMcpServer\Seo\SchemaComparison;
use Mintfull\MintyMcpServer\Seo\SeoLinks;
use Mintfull\MintyMcpServer\Seo\SeoRepository;
use Mintfull\MintyMcpServer\Seo\SitemapParser;
use Mintfull\MintyMcpServer\Seo\TextChecks;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Audits of the shop's public pages as a visitor gets them: one page, its links, its sitemap,
 * the structured data of a product page. Only the shop's own https domains are requested,
 * on public addresses, with limits of size, time and requests per call.
 */
final class SeoPageTools implements ToolProviderInterface
{
    private const SLOW_MS = 2000;
    private const SITEMAP_BYTES = 10 * 1024 * 1024;
    private const SITEMAP_FILES = 20;
    /** Addresses kept to draw the sample from: 20 files of 10 MB list millions, all counted, not all kept. */
    private const SITEMAP_KEPT = 50000;
    private const SKIPPED_EXTENSIONS = '/\.(jpe?g|png|gif|webp|avif|svg|ico|pdf|zip|gz|css|js|json|xml|txt|woff2?|ttf|eot|mp4|webm|mp3)$/i';
    private const FETCH_HELP = 'Only the https addresses of this shop are fetched (redirects included), as a visitor without session; '
        . 'a shop behind an HTTP password (pre-production) is refused with a clear error.';

    public function __construct(
        private readonly ShopFetcherFactory $fetchers,
        private readonly SeoRepository $repository,
        private readonly SeoLinks $links,
        private readonly RootFiles $files,
        private readonly ProductOffer $offers,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $repository = new SeoRepository($db);

        return new self(
            new ShopFetcherFactory($repository, new CurlPageClient()),
            $repository,
            new SeoLinks(),
            new RootFiles(_PS_ROOT_DIR_),
            new ProductOffer(),
            new LanguageResolver()
        );
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'seo_audit_page',
                'SEO: audit a public page',
                'Fetch one public page of this shop and return what a search engine reads on it: status and redirects, title, meta description, '
                . 'robots directives (meta and X-Robots-Tag), canonical, hreflang, headings, images without alternative text, links, JSON-LD types, '
                . 'number of words, and warnings. Use it after a change: a value in the database does not prove what the theme prints. ' . self::FETCH_HELP,
                ['url' => Schema::string('An https address of this shop, or a path from its root such as "/en/3-clothes".')],
                ['url'],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->auditPage($args, $ctx)
            ),
            new ToolDefinition(
                'seo_check_links',
                'SEO: check internal links',
                'Follow the internal links of the shop from a page, breadth first, and report broken links (with the pages linking to them), '
                . 'redirect chains and slow pages. Links with a query string (filters, sorting, cart actions) and files are not followed; '
                . 'external links are counted, never fetched. At most 60 seconds per call. ' . self::FETCH_HELP,
                [
                    'url' => Schema::string('Starting page: an https address of this shop or a path from its root. Defaults to the home page "/".'),
                    'max_pages' => Schema::integer('Pages fetched at most, 1-100, default 30.', 1, 100),
                ],
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->checkLinks($args, $ctx)
            ),
            new ToolDefinition(
                'seo_audit_sitemap',
                'SEO: audit the sitemap',
                'Read the XML sitemaps of the shop (the Sitemap lines of robots.txt, else the index of the Google sitemap module), count their '
                . 'addresses, flag addresses outside the shop, and fetch a sample of them to find the ones that do not answer 200. ' . self::FETCH_HELP,
                ['sample' => Schema::integer('Listed addresses to fetch and check, 0-50, default 20.', 0, 50)],
                [],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->auditSitemap($args, $ctx)
            ),
            new ToolDefinition(
                'seo_audit_product_schema',
                'SEO: check product structured data',
                'Fetch the public page of one product and compare its structured data (JSON-LD Product) with the shop: name, brand, reference, '
                . 'GTIN, MPN, price with tax, currency and availability. Answer engines trust what the page prints: a mismatch misleads them. '
                . 'A theme that prints no Product JSON-LD is said plainly: that is a theme matter. ' . self::FETCH_HELP,
                [
                    'product_id' => Schema::id('Product id (see products_search or catalog_find_products).'),
                    'product_attribute_id' => Schema::id('Combination id, for the page of that combination.'),
                    'language' => Schema::string('Language ISO code of the page. Defaults to the shop default language.'),
                ],
                ['product_id'],
                Capability::SEO_READ,
                fn (Args $args, AuthContext $ctx): array => $this->productSchema($args, $ctx),
                alsoRequires: [Capability::PRODUCTS_READ]
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function auditPage(Args $args, AuthContext $ctx): array
    {
        $fetcher = $this->fetchers->forShop($ctx->idShop, 30, 10);
        $url = $fetcher->absolute($args->requireString('url', 2048));
        $result = $fetcher->fetch($url);
        ShopFetcher::assertNotBehindAuth($result);
        $response = $result->response;
        $answer = [
            'url' => $url,
            'status' => $result->status(),
            'final_url' => $result->finalUrl,
            'redirects' => $result->redirects,
            'time_ms' => $result->timeMs,
            'x_robots_tag' => $response?->header('x-robots-tag'),
        ];
        $warnings = self::fetchWarnings($result);
        if (null === $response || !$result->isOk() || !$response->isHtml()) {
            return $answer + ['warnings' => $warnings];
        }
        $page = PageAnalyzer::analyze($response->body, $result->finalUrl);
        $internal = count(array_filter($page['links'], [$fetcher, 'isShopUrl']));
        $h1 = count(array_filter($page['headings'], static fn (array $heading): bool => 1 === $heading['level']));
        $warnings = array_merge($warnings, self::pageWarnings($page, $h1, $result->finalUrl, $response->header('x-robots-tag'), count($this->languages->languages($ctx->idShop))));

        return $answer + [
            'title' => $page['title'],
            'meta_description' => $page['meta_description'],
            'meta_robots' => $page['meta_robots'],
            'canonical' => $page['canonical'],
            'hreflang' => $page['hreflang'],
            'headings' => $page['headings'],
            'images' => $page['images'],
            'links' => ['internal' => $internal, 'external' => count($page['links']) - $internal],
            'json_ld' => array_map(static fn (array $object): array => array_filter([
                'type' => $object['@type'] ?? null,
                'name' => isset($object['name']) && is_scalar($object['name']) ? (string) $object['name'] : null,
            ], static fn ($value): bool => null !== $value), $page['json_ld']),
            'json_ld_invalid_blocks' => $page['json_ld_errors'],
            'word_count' => $page['word_count'],
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkLinks(Args $args, AuthContext $ctx): array
    {
        $maxPages = (int) $args->int('max_pages', 30, 1, 100);
        $fetcher = $this->fetchers->forShop($ctx->idShop, 60, $maxPages * 3 + 10);
        $start = $fetcher->absolute((string) $args->string('url', '/', 2048));

        $queue = [$start];
        $seen = [$start => true];
        $linkedFrom = [];
        $external = [];
        $broken = [];
        $chains = [];
        $slow = [];
        $checked = 0;
        $stopped = null;
        while ([] !== $queue) {
            if ($checked >= $maxPages) {
                $stopped = 'max_pages';
                break;
            }
            if (!$fetcher->timeLeft()) {
                $stopped = 'time_limit';
                break;
            }
            $url = array_shift($queue);
            $result = $fetcher->fetch($url, 1024 * 1024);
            if (0 === $checked) {
                ShopFetcher::assertNotBehindAuth($result);
            }
            if (in_array($result->stopped, [FetchResult::TIME_LIMIT, FetchResult::REQUEST_LIMIT], true)) {
                $stopped = 'time_limit';
                break;
            }
            ++$checked;
            $status = $result->status();
            $outsideShop = FetchResult::OUTSIDE_SHOP === $result->stopped;
            if (count($result->redirects) > 1 || $outsideShop) {
                $chains[] = ['url' => $url, 'redirects' => $result->redirects, 'final_url' => $result->finalUrl, 'outside_shop' => $outsideShop];
            }
            if (!$outsideShop && ($status < 200 || $status >= 300)) {
                $broken[] = ['url' => $url, 'status' => $status, 'error' => $result->error(), 'linked_from' => $linkedFrom[$url] ?? []];
            }
            if ($result->timeMs > self::SLOW_MS) {
                $slow[] = ['url' => $url, 'time_ms' => $result->timeMs];
            }
            if (null === $result->response || !$result->isOk() || !$result->response->isHtml()) {
                continue;
            }
            foreach (PageAnalyzer::analyze($result->response->body, $result->finalUrl)['links'] as $link) {
                if (!$fetcher->isShopUrl($link)) {
                    if (1 === preg_match('#^https?://#i', $link)) {
                        $external[$link] = true;
                    }
                    continue;
                }
                if (str_contains($link, '?') || 1 === preg_match(self::SKIPPED_EXTENSIONS, (string) parse_url($link, PHP_URL_PATH))) {
                    continue;
                }
                if (count($linkedFrom[$link] ?? []) < 5 && !in_array($url, $linkedFrom[$link] ?? [], true)) {
                    $linkedFrom[$link][] = $url;
                }
                if (!isset($seen[$link])) {
                    $seen[$link] = true;
                    $queue[] = $link;
                }
            }
        }

        return [
            'start' => $start,
            'pages_checked' => $checked,
            'broken' => $broken,
            'redirect_chains' => $chains,
            'slow_pages' => $slow,
            'external_links' => count($external),
            'not_visited' => count($queue),
            'stopped_early' => $stopped,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function auditSitemap(Args $args, AuthContext $ctx): array
    {
        $sampleSize = (int) $args->int('sample', 20, 0, 50);
        $idShop = $ctx->idShop;
        $fetcher = $this->fetchers->forShop($idShop, 60, self::SITEMAP_FILES + $sampleSize * 3 + 5);
        $robots = RobotsTxt::parse($this->files->read(RootFiles::ROBOTS)['content'] ?? '');
        $announced = $robots->sitemaps;
        $warnings = [];
        $roots = array_values(array_filter($announced, [$fetcher, 'isShopUrl']));
        if (count($roots) < count($announced)) {
            $warnings[] = ['code' => 'sitemap_outside_shop', 'why' => 'A Sitemap line of robots.txt points outside this shop\'s https domains: it was not read.'];
        }
        if ([] === $roots) {
            $physical = '/';
            foreach ($this->repository->shopUrls($idShop) as $url) {
                if ($url['main']) {
                    $physical = $url['physical_uri'];
                }
            }
            $roots = [$fetcher->origin() . rtrim($physical, '/') . '/' . $idShop . '_index_sitemap.xml'];
            $warnings[] = ['code' => 'not_in_robots_txt', 'why' => 'robots.txt has no Sitemap line for this shop: search engines are not told where the sitemap is.'];
        }

        $queue = $roots;
        $files = [];
        $locations = [];
        $listed = 0;
        $outside = 0;
        while ([] !== $queue && count($files) < self::SITEMAP_FILES) {
            $url = array_shift($queue);
            $result = $fetcher->fetch($url, self::SITEMAP_BYTES);
            ShopFetcher::assertNotBehindAuth($result);
            $file = ['url' => $url, 'status' => $result->status(), 'type' => null, 'url_count' => null];
            if ($result->isOk() && null !== $result->response) {
                $parsed = SitemapParser::parse($result->response->body);
                $file['type'] = $parsed['type'];
                if ('index' === $parsed['type']) {
                    foreach ($parsed['locations'] as $child) {
                        if ($fetcher->isShopUrl($child)) {
                            $queue[] = $child;
                        } else {
                            ++$outside;
                        }
                    }
                    $file['url_count'] = count($parsed['locations']);
                } elseif ('urlset' === $parsed['type']) {
                    $file['url_count'] = count($parsed['locations']);
                    foreach ($parsed['locations'] as $location) {
                        if ($fetcher->isShopUrl($location)) {
                            ++$listed;
                            if (count($locations) < self::SITEMAP_KEPT) {
                                $locations[] = $location;
                            }
                        } else {
                            ++$outside;
                        }
                    }
                } else {
                    $warnings[] = ['code' => 'invalid_xml', 'url' => $url, 'why' => $result->response->truncated ? 'The file is over 10 MB: it was not read whole.' : 'The file is not a valid XML sitemap.'];
                }
            } else {
                $warnings[] = ['code' => 'sitemap_unreachable', 'url' => $url, 'why' => sprintf('The sitemap answered %d%s.', $result->status(), null === $result->error() ? '' : ' (' . $result->error() . ')')];
            }
            $files[] = $file;
            unset($result, $parsed);
        }
        if ([] !== $queue) {
            $warnings[] = ['code' => 'too_many_files', 'why' => sprintf('Only the first %d sitemap files were read.', self::SITEMAP_FILES)];
        }
        if ($listed > count($locations)) {
            $warnings[] = ['code' => 'sample_from_first_urls', 'why' => sprintf('The sample was drawn from the first %d addresses listed.', self::SITEMAP_KEPT)];
        }
        if ($outside > 0) {
            $warnings[] = ['code' => 'urls_outside_shop', 'why' => sprintf('%d listed addresses are not https addresses of this shop.', $outside)];
        }

        $errors = [];
        foreach (SitemapParser::sample($locations, $sampleSize) as $location) {
            if (!$fetcher->timeLeft()) {
                $warnings[] = ['code' => 'sample_incomplete', 'why' => 'The time limit was reached before the whole sample was checked.'];
                break;
            }
            $result = $fetcher->fetch($location, 256 * 1024);
            if (!$result->isOk()) {
                $errors[] = ['url' => $location, 'status' => $result->status(), 'final_url' => $result->finalUrl, 'error' => $result->error()];
            }
        }
        $module = $this->repository->moduleActive('gsitemap', $idShop);
        if (true !== $module) {
            $warnings[] = ['code' => 'module_inactive', 'why' => 'The Google sitemap module (gsitemap) is not active on this shop: the sitemap is not kept up to date by PrestaShop.'];
        }

        return [
            'sitemap_module' => ['installed' => null !== $module, 'active' => true === $module],
            'robots_txt_sitemaps' => $announced,
            'files' => $files,
            'url_count' => $listed,
            'sample_checked' => min($sampleSize, count($locations)),
            'sample_errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productSchema(Args $args, AuthContext $ctx): array
    {
        $idShop = $ctx->idShop;
        $idProduct = $args->requireInt('product_id', 1);
        $idAttribute = (int) $args->int('product_attribute_id', 0, 1);
        $idLang = $this->languages->resolveIdLang($args->string('language'), $idShop, $ctx->idLang);
        $facts = $this->repository->productFacts($idShop, $idLang, $idProduct);
        if (null === $facts) {
            throw new NotFoundException(sprintf('No product %d on this shop.', $idProduct), 'Find the product id with products_search or catalog_find_products.');
        }
        if ($idAttribute > 0 && !$this->repository->combinationBelongs($idProduct, $idAttribute, $idShop)) {
            throw new InvalidArgumentsException(sprintf('The combination %d is not one of product %d on this shop.', $idAttribute, $idProduct), 'Find its combinations with product_get.');
        }
        $offer = $this->offers->read($idProduct, $idAttribute, $idShop);
        $fetcher = $this->fetchers->forShop($idShop, 30, 10);
        $url = $fetcher->absolute($this->links->product($idProduct, $idLang, $idShop, $idAttribute));
        $result = $fetcher->fetch($url);
        ShopFetcher::assertNotBehindAuth($result);
        if (!$result->isOk() || null === $result->response) {
            throw new ToolException(
                sprintf('The product page %s answered %d%s.', $result->finalUrl, $result->status(), null === $result->error() ? '' : ' (' . $result->error() . ')'),
                'Check that the product is displayed on this shop, or audit the address with seo_audit_page.'
            );
        }
        $comparison = SchemaComparison::compare(PageAnalyzer::analyze($result->response->body, $result->finalUrl)['json_ld'], [
            'name' => $facts['name'],
            'brand' => $facts['brand'],
            'reference' => $facts['reference'],
            'ean13' => $facts['ean13'],
            'upc' => $facts['upc'],
            'isbn' => $facts['isbn'],
            'mpn' => $facts['mpn'],
            'price' => $offer['price'],
            'currency' => $offer['currency'],
            'availability' => SchemaComparison::expectedAvailability($facts['active'], $offer['stock_managed'], $offer['quantity'], $offer['orderable_out_of_stock']),
        ]);

        return ['url' => $result->finalUrl, 'language' => $this->languages->isoCode($idLang, $idShop)] + $comparison
            + (null === $comparison['product'] ? ['note' => 'The page prints no JSON-LD Product: the theme (or a module) must print it, no product data can fix that.'] : []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function fetchWarnings(FetchResult $result): array
    {
        $warnings = [];
        if (FetchResult::OUTSIDE_SHOP === $result->stopped) {
            $warnings[] = ['code' => 'redirect_outside_shop', 'location' => $result->finalUrl, 'why' => 'The page redirects outside the shop\'s https domains: not followed.'];
        } elseif (FetchResult::TOO_MANY_REDIRECTS === $result->stopped) {
            $warnings[] = ['code' => 'too_many_redirects', 'why' => sprintf('More than %d redirects.', ShopFetcher::MAX_REDIRECTS)];
        } elseif (null !== $result->stopped) {
            $warnings[] = ['code' => 'not_fetched', 'why' => 'The time limit of the call was reached.'];
        }
        if (count($result->redirects) > 1) {
            $warnings[] = ['code' => 'redirect_chain', 'why' => 'More than one redirect before the page: link to the final address.'];
        }
        $response = $result->response;
        if (null !== $response && null === $result->stopped) {
            if (0 === $response->status) {
                $warnings[] = ['code' => 'no_answer', 'why' => (string) $response->error];
            } elseif (200 !== $response->status) {
                $warnings[] = ['code' => 'not_ok', 'why' => sprintf('The page answers %d.', $response->status)];
            } elseif (!$response->isHtml()) {
                $warnings[] = ['code' => 'not_html', 'why' => 'The page is not HTML: ' . (string) $response->header('content-type')];
            }
            if ($response->truncated) {
                $warnings[] = ['code' => 'truncated', 'why' => 'The page is over 2 MB: only the start was read.'];
            }
        }
        if ($result->timeMs > self::SLOW_MS) {
            $warnings[] = ['code' => 'slow_page', 'why' => sprintf('The page took %d ms.', $result->timeMs)];
        }

        return $warnings;
    }

    /**
     * @param array{title: ?string, meta_description: ?string, meta_robots: ?string, canonical: ?string, hreflang: list<array{language: string, url: string}>, headings: list<array{level: int, text: string}>, images: array{count: int, without_alt: int, without_alt_sources: list<string>}, links: list<string>, json_ld: list<array<string, mixed>>, json_ld_errors: int, word_count: int} $page
     *
     * @return list<array<string, mixed>>
     */
    public static function pageWarnings(array $page, int $h1, string $finalUrl, ?string $xRobotsTag, int $languages): array
    {
        $warnings = [];
        if (null === $page['title'] || '' === $page['title']) {
            $warnings[] = ['code' => 'no_title', 'why' => 'The page has no title.'];
        } elseif (TextChecks::length($page['title']) > TextChecks::TITLE_MAX) {
            $warnings[] = ['code' => 'title_too_long', 'why' => sprintf('The title is %d characters: past %d, a search result cuts it.', TextChecks::length($page['title']), TextChecks::TITLE_MAX)];
        }
        if (null === $page['meta_description'] || '' === $page['meta_description']) {
            $warnings[] = ['code' => 'no_meta_description', 'why' => 'The page has no meta description: search engines pick a snippet themselves.'];
        } elseif (TextChecks::length($page['meta_description']) > TextChecks::DESCRIPTION_MAX) {
            $warnings[] = ['code' => 'description_too_long', 'why' => sprintf('The meta description is past %d characters.', TextChecks::DESCRIPTION_MAX)];
        }
        if (0 === $h1) {
            $warnings[] = ['code' => 'no_h1', 'why' => 'The page has no h1 heading.'];
        } elseif ($h1 > 1) {
            $warnings[] = ['code' => 'several_h1', 'why' => sprintf('The page has %d h1 headings.', $h1)];
        }
        if (null !== $page['canonical'] && rtrim($page['canonical'], '/') !== rtrim($finalUrl, '/')) {
            $warnings[] = ['code' => 'canonical_elsewhere', 'canonical' => $page['canonical'], 'why' => 'The canonical points to another address: search engines index that one instead.'];
        }
        if (PageAnalyzer::isNoindex($page['meta_robots']) || PageAnalyzer::isNoindex($xRobotsTag)) {
            $warnings[] = ['code' => 'noindex', 'why' => 'The page tells search engines not to index it.'];
        }
        if ($languages > 1 && count($page['hreflang']) < $languages) {
            $warnings[] = ['code' => 'missing_hreflang', 'why' => sprintf('%d hreflang links for %d languages.', count($page['hreflang']), $languages)];
        }
        if ($page['images']['without_alt'] > 0) {
            $warnings[] = ['code' => 'images_without_alt', 'why' => sprintf('%d of %d images have no alternative text.', $page['images']['without_alt'], $page['images']['count'])];
        }
        if ($page['json_ld_errors'] > 0) {
            $warnings[] = ['code' => 'invalid_json_ld', 'why' => sprintf('%d JSON-LD blocks are not valid JSON: search engines ignore them.', $page['json_ld_errors'])];
        }

        return $warnings;
    }
}
