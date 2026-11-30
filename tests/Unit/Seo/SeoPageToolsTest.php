<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Seo\Fetch\PageClient;
use Mintfull\MintyMcpServer\Seo\Fetch\PageResponse;
use Mintfull\MintyMcpServer\Seo\Fetch\ShopFetcher;
use Mintfull\MintyMcpServer\Seo\Fetch\ShopFetcherFactory;
use Mintfull\MintyMcpServer\Seo\ProductOffer;
use Mintfull\MintyMcpServer\Seo\RootFiles;
use Mintfull\MintyMcpServer\Seo\SeoLinks;
use Mintfull\MintyMcpServer\Seo\SeoRepository;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\SeoPageTools;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * The page audits run against a scripted client: no request ever leaves the test.
 */
final class SeoPageToolsTest extends SeoTestCase
{
    private const HTML = ['content-type' => 'text/html; charset=utf-8'];

    private PageClient&MockObject $client;
    private SeoRepository&MockObject $repository;
    private RootFiles&MockObject $files;
    private ProductOffer&MockObject $offers;

    /** @var array<string, PageResponse> scripted answers by URL */
    private array $pages = [];

    /** @var list<string> */
    private array $requested = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(PageClient::class);
        $this->client->method('get')->willReturnCallback(function (string $url): PageResponse {
            $this->requested[] = $url;

            return $this->pages[$url] ?? new PageResponse(404, self::HTML, '<html><body>Not found</body></html>', 10);
        });
        $this->repository = $this->createMock(SeoRepository::class);
        $this->files = $this->createMock(RootFiles::class);
        $this->offers = $this->createMock(ProductOffer::class);
    }

    public function testAuditPage_OtherSite_IsRefusedBeforeAnyRequest(): void
    {
        try {
            $this->call($this->tools(), 'seo_audit_page', ['url' => 'https://evil.example/']);
            self::fail('Expected a refusal');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString('not an address of this shop', $e->getMessage());
        }
        self::assertSame([], $this->requested);
    }

    public function testAuditPage_ShopBehindHttpPassword_GivesAClearError(): void
    {
        $this->pages['https://shop.example/'] = new PageResponse(401, ['www-authenticate' => 'Basic realm="preprod"'], '', 5);

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('behind an HTTP password');

        $this->call($this->tools(), 'seo_audit_page', ['url' => '/']);
    }

    public function testAuditPage_Page_ReturnsWhatSearchEnginesRead(): void
    {
        $this->pages['https://shop.example/fr/'] = new PageResponse(200, self::HTML + ['x-robots-tag' => 'noindex'], '<html><head><title>Accueil</title>'
            . '<meta name="description" content="' . str_repeat('d', 120) . '"><link rel="canonical" href="https://shop.example/fr/"></head>'
            . '<body><h1>Bienvenue</h1><a href="/fr/2-soins">Soins</a><a href="https://other.example/">x</a></body></html>', 40);

        $result = $this->call($this->tools(), 'seo_audit_page', ['url' => 'https://shop.example/fr/']);

        self::assertSame([200, 'Accueil', ['internal' => 1, 'external' => 1], 'noindex'], [$result['status'], $result['title'], $result['links'], $result['x_robots_tag']]);
        self::assertSame(['noindex'], array_column($result['warnings'], 'code'));
    }

    public function testAuditPage_RedirectOutsideTheShop_IsReportedNotFollowed(): void
    {
        $this->pages['https://shop.example/old'] = new PageResponse(301, ['location' => 'https://evil.example/'], '', 5);

        $result = $this->call($this->tools(), 'seo_audit_page', ['url' => '/old']);

        self::assertSame(['https://shop.example/old'], $this->requested);
        self::assertSame('redirect_outside_shop', $result['warnings'][0]['code']);
    }

    public function testCheckLinks_Shop_ReportsBrokenLinksWithTheirPages(): void
    {
        $this->pages['https://shop.example/'] = new PageResponse(200, self::HTML, '<html><body>'
            . '<a href="/fr/2-soins">Soins</a><a href="/fr/gone">Gone</a><a href="/fr/2-soins?order=price">Sorted</a>'
            . '<a href="/img/logo.png">Logo</a><a href="https://other.example/">Out</a></body></html>', 10);
        $this->pages['https://shop.example/fr/2-soins'] = new PageResponse(200, self::HTML, '<html><body><a href="/">Home</a><a href="/fr/gone">Gone</a></body></html>', 2500);

        $result = $this->call($this->tools(), 'seo_check_links');

        self::assertSame(3, $result['pages_checked']);
        self::assertSame([['url' => 'https://shop.example/fr/gone', 'status' => 404, 'error' => null, 'linked_from' => ['https://shop.example/', 'https://shop.example/fr/2-soins']]], $result['broken']);
        self::assertSame([['url' => 'https://shop.example/fr/2-soins', 'time_ms' => 2500]], $result['slow_pages']);
        self::assertSame(1, $result['external_links']);
        self::assertNull($result['stopped_early']);
        self::assertNotContains('https://shop.example/fr/2-soins?order=price', $this->requested);
        self::assertNotContains('https://shop.example/img/logo.png', $this->requested);
    }

    public function testCheckLinks_MaxPages_StopsEarly(): void
    {
        $this->pages['https://shop.example/'] = new PageResponse(200, self::HTML, '<a href="/a">a</a><a href="/b">b</a>', 10);

        $result = $this->call($this->tools(), 'seo_check_links', ['max_pages' => 1]);

        self::assertSame([1, 'max_pages', 2], [$result['pages_checked'], $result['stopped_early'], $result['not_visited']]);
    }

    public function testAuditSitemap_IndexAndSample_AreChecked(): void
    {
        $this->files->method('read')->willReturn(['content' => "Sitemap: https://shop.example/1_index_sitemap.xml\nSitemap: https://evil.example/s.xml\n", 'size' => 60, 'last_modified' => '', 'truncated' => false]);
        $this->repository->method('moduleActive')->willReturn(true);
        $this->pages['https://shop.example/1_index_sitemap.xml'] = new PageResponse(200, ['content-type' => 'application/xml'], '<sitemapindex><sitemap><loc>https://shop.example/1_fr_0_sitemap.xml</loc></sitemap></sitemapindex>', 5);
        $this->pages['https://shop.example/1_fr_0_sitemap.xml'] = new PageResponse(200, ['content-type' => 'application/xml'], '<urlset>'
            . '<url><loc>https://shop.example/fr/</loc></url><url><loc>https://shop.example/fr/old</loc></url><url><loc>http://shop.example/fr/x</loc></url></urlset>', 5);
        $this->pages['https://shop.example/fr/'] = new PageResponse(200, self::HTML, '', 5);

        $result = $this->call($this->tools(), 'seo_audit_sitemap');

        self::assertSame(2, $result['url_count']);
        self::assertSame([['url' => 'https://shop.example/fr/old', 'status' => 404, 'final_url' => 'https://shop.example/fr/old', 'error' => null]], $result['sample_errors']);
        self::assertSame(['sitemap_outside_shop', 'urls_outside_shop'], array_column($result['warnings'], 'code'));
        self::assertNotContains('https://evil.example/s.xml', $this->requested);
    }

    public function testAuditProductSchema_UnknownProduct_IsNotFound(): void
    {
        $this->repository->method('productFacts')->willReturn(null);

        $this->expectException(NotFoundException::class);

        $this->call($this->tools(), 'seo_audit_product_schema', ['product_id' => 404]);
    }

    public function testAuditProductSchema_StalePrice_IsAMismatch(): void
    {
        $this->repository->method('productFacts')->willReturn([
            'id' => 12, 'name' => 'Baume', 'reference' => 'BAU', 'ean13' => '', 'upc' => '', 'isbn' => '', 'mpn' => '', 'brand' => '', 'active' => true, 'condition' => 'new',
        ]);
        $this->offers->method('read')->willReturn(['price' => 24.9, 'currency' => 'EUR', 'quantity' => 3, 'orderable_out_of_stock' => false, 'stock_managed' => true]);
        $this->pages['https://shop.example/fr/soins/12-baume.html'] = new PageResponse(200, self::HTML, '<html><head><script type="application/ld+json">'
            . '{"@type":"Product","name":"Baume","sku":"BAU","offers":{"price":"19.90","priceCurrency":"EUR","availability":"https://schema.org/InStock"}}'
            . '</script></head><body></body></html>', 30);

        $result = $this->call($this->tools(), 'seo_audit_product_schema', ['product_id' => 12]);

        self::assertSame([['field' => 'price', 'printed' => 19.9, 'in_shop' => 24.9]], $result['mismatches']);
        self::assertSame('https://shop.example/fr/soins/12-baume.html', $result['url']);
    }

    public function testAuditProductSchema_ForeignCombination_IsRefused(): void
    {
        $this->repository->method('productFacts')->willReturn([
            'id' => 12, 'name' => 'Baume', 'reference' => '', 'ean13' => '', 'upc' => '', 'isbn' => '', 'mpn' => '', 'brand' => '', 'active' => true, 'condition' => 'new',
        ]);
        $this->repository->method('combinationBelongs')->willReturn(false);

        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools(), 'seo_audit_product_schema', ['product_id' => 12, 'product_attribute_id' => 99]);
    }

    private function tools(): SeoPageTools
    {
        $fetchers = $this->createStub(ShopFetcherFactory::class);
        $fetchers->method('forShop')->willReturnCallback(fn (int $idShop, int $budget = 60, int $maxRequests = 250): ShopFetcher => new ShopFetcher(
            $this->client,
            static fn (string $host): array => ['51.38.1.1'],
            ['shop.example'],
            'https://shop.example',
            $budget,
            $maxRequests
        ));
        $links = $this->createStub(SeoLinks::class);
        $links->method('product')->willReturn('https://shop.example/fr/soins/12-baume.html');
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('isoCode')->willReturn('fr');
        $languages->method('languages')->willReturn([['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français']]);

        return new SeoPageTools($fetchers, $this->repository, $links, $this->files, $this->offers, $languages);
    }
}
