<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Seo\Fetch\ShopFetcherFactory;
use Mintfull\MintyMcpServer\Seo\LlmsTxt;
use Mintfull\MintyMcpServer\Seo\MetaPageWriter;
use Mintfull\MintyMcpServer\Seo\ProductOffer;
use Mintfull\MintyMcpServer\Seo\RobotsGenerator;
use Mintfull\MintyMcpServer\Seo\RootFiles;
use Mintfull\MintyMcpServer\Seo\SeoAuditService;
use Mintfull\MintyMcpServer\Seo\SeoLinks;
use Mintfull\MintyMcpServer\Seo\SeoRepository;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\SeoAuditTools;
use Mintfull\MintyMcpServer\Tool\SeoPageTools;
use Mintfull\MintyMcpServer\Tool\SeoTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class SeoToolsTest extends SeoTestCase
{
    private SeoRepository&MockObject $repository;
    private RootFiles&MockObject $files;
    private MetaPageWriter&MockObject $writer;
    private RobotsGenerator&MockObject $generator;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(SeoRepository::class);
        $this->files = $this->createMock(RootFiles::class);
        $this->writer = $this->createMock(MetaPageWriter::class);
        $this->generator = $this->createMock(RobotsGenerator::class);
        $this->repository->method('shopUrls')->willReturn([
            ['domain' => 'shop.example', 'domain_ssl' => 'shop.example', 'physical_uri' => '/', 'virtual_uri' => '', 'main' => true, 'active' => true],
        ]);
        $this->files->method('isWritable')->willReturn(true);
        \Configuration::$values['PS_SHOP_NAME'] = 'Maison Test';
    }

    /**
     * @param array{0: Capability, 1: list<Capability>, 2: bool, 3: bool} $expected
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasItsRightsAndAnnotations(string $name, array $expected): void
    {
        $tool = null;
        foreach ($this->providers() as $provider) {
            foreach ($provider->getTools() as $candidate) {
                if ($name === $candidate->name) {
                    $tool = $candidate;
                }
            }
        }

        self::assertNotNull($tool, $name);
        self::assertSame($expected, [$tool->capability, $tool->alsoRequires, $tool->readOnly, $tool->destructive]);
    }

    /**
     * @return array<string, array{string, array{Capability, list<Capability>, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        $read = static fn (Capability $capability, array $also = []): array => [$capability, $also, true, false];

        return [
            'seo_get_settings' => ['seo_get_settings', $read(Capability::SEO_READ)],
            'seo_list_meta_pages' => ['seo_list_meta_pages', $read(Capability::SEO_READ)],
            'seo_update_meta_page' => ['seo_update_meta_page', [Capability::SEO_UPDATE, [], false, false]],
            'seo_get_robots_txt' => ['seo_get_robots_txt', $read(Capability::SEO_READ)],
            'seo_generate_robots_txt' => ['seo_generate_robots_txt', [Capability::SEO_UPDATE, [], false, true]],
            'seo_get_llms_txt' => ['seo_get_llms_txt', $read(Capability::SEO_READ)],
            'seo_generate_llms_txt' => ['seo_generate_llms_txt', [Capability::SEO_UPDATE, [], false, true]],
            'seo_check_ai_crawler_access' => ['seo_check_ai_crawler_access', $read(Capability::SEO_READ)],
            'seo_audit_products' => ['seo_audit_products', $read(Capability::SEO_READ, [Capability::PRODUCTS_READ])],
            'seo_audit_categories' => ['seo_audit_categories', $read(Capability::SEO_READ, [Capability::PRODUCTS_READ])],
            'seo_audit_cms_pages' => ['seo_audit_cms_pages', $read(Capability::SEO_READ, [Capability::CMS_READ])],
            'seo_audit_brands' => ['seo_audit_brands', $read(Capability::SEO_READ, [Capability::BRANDS_READ])],
            'seo_audit_product_completeness' => ['seo_audit_product_completeness', $read(Capability::PRODUCTS_READ)],
            'seo_audit_store_policies' => ['seo_audit_store_policies', $read(Capability::CMS_READ)],
            'seo_audit_page' => ['seo_audit_page', $read(Capability::SEO_READ)],
            'seo_check_links' => ['seo_check_links', $read(Capability::SEO_READ)],
            'seo_audit_sitemap' => ['seo_audit_sitemap', $read(Capability::SEO_READ)],
            'seo_audit_product_schema' => ['seo_audit_product_schema', $read(Capability::SEO_READ, [Capability::PRODUCTS_READ])],
        ];
    }

    public function testGetTools_AllProviders_NamesAndArgumentsFollowTheConventions(): void
    {
        $names = [];
        foreach ($this->providers() as $provider) {
            foreach ($provider->getTools() as $tool) {
                $names[] = $tool->name;
                self::assertMatchesRegularExpression('/^seo_[a-z_]+$/', $tool->name);
                self::assertLessThanOrEqual(64, strlen($tool->name));
                foreach (array_keys($tool->properties) as $property) {
                    self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $property, $tool->name);
                }
            }
        }

        self::assertCount(18, array_unique($names));
    }

    public function testGetPrompts_Prompts_OnlyNameRegisteredTools(): void
    {
        $tools = [];
        foreach ($this->providers() as $provider) {
            foreach ($provider->getTools() as $tool) {
                $tools[] = $tool->name;
            }
        }
        $prompts = $this->tools()->getPrompts();
        self::assertSame(['seo_audit', 'seo_aeo_audit'], array_map(static fn ($prompt): string => $prompt->name, $prompts));

        foreach ($prompts as $prompt) {
            $text = ($prompt->builder)([], $this->context());
            self::assertStringContainsString('Maison Test', $text);
            preg_match_all('/\bseo_[a-z_]+/', $text, $mentioned);
            self::assertSame([], array_values(array_diff($mentioned[0], $tools)), $prompt->name);
        }
    }

    public function testGenerateRobots_DryRunByDefault_WritesNothing(): void
    {
        $this->repository->method('allShopIds')->willReturn([1]);
        $this->files->method('read')->willReturn(['content' => "User-agent: *\n# my line\n", 'size' => 24, 'last_modified' => '2026-11-01T00:00:00+00:00', 'truncated' => false]);
        $this->generator->method('rules')->willReturn(['Allow' => [], 'GB' => ['?order=']]);
        $this->generator->expects(self::never())->method('generate');

        $result = $this->call($this->tools(), 'seo_generate_robots_txt');

        self::assertTrue($result['dry_run']);
        self::assertSame("User-agent: *\n# my line\n", $result['previous_content']);
        self::assertSame(['Allow' => [], 'GB' => ['?order=']], $result['generator_rules']);
    }

    public function testGenerateRobots_MultistoreWithoutAllShops_IsRefused(): void
    {
        $this->repository->method('allShopIds')->willReturn([1, 2]);
        $this->generator->expects(self::never())->method('generate');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('one file for the 2 shops');

        $this->call($this->tools(), 'seo_generate_robots_txt', ['dry_run' => false]);
    }

    public function testGenerateRobots_AllShopsByAnEmployeeOfOneShop_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->repository->method('allShopIds')->willReturn([1, 2]);
        $this->generator->expects(self::never())->method('generate');

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools(), 'seo_generate_robots_txt', ['dry_run' => false, 'all_shops' => true]);
    }

    public function testGenerateRobots_AllShopsBySuperAdmin_RegeneratesTheFile(): void
    {
        \Shop::$multistore = true;
        $this->repository->method('allShopIds')->willReturn([1, 2]);
        $this->files->method('read')->willReturnOnConsecutiveCalls(
            ['content' => 'old', 'size' => 3, 'last_modified' => '', 'truncated' => false],
            ['content' => 'new', 'size' => 3, 'last_modified' => '', 'truncated' => false]
        );
        $this->generator->expects(self::once())->method('generate')->willReturn(true);

        $result = $this->call($this->tools(), 'seo_generate_robots_txt', ['dry_run' => false, 'all_shops' => true], self::superAdmin());

        self::assertSame(['old', 'new', true, [1, 2]], [$result['previous_content'], $result['content'], $result['changed'], $result['shops_sharing_the_file']]);
    }

    public function testGenerateLlms_DryRun_ProposesContentFromTheShop(): void
    {
        $this->givenLlmsSources();
        $this->files->method('read')->willReturn(null);
        $this->files->expects(self::never())->method('write');

        $result = $this->call($this->tools(), 'seo_generate_llms_txt', ['summary' => 'Cosmétiques naturels.']);

        self::assertTrue($result['dry_run']);
        self::assertFalse($result['written']);
        self::assertStringStartsWith("# Maison Test\n\n> Cosmétiques naturels.", $result['content']);
        self::assertStringContainsString('- [Soins](https://shop.example/fr/3-soins)', $result['content']);
        self::assertStringContainsString('- [CGV](https://shop.example/fr/content/3-cgv)', $result['content']);
        self::assertStringContainsString('- [Contact](https://shop.example/fr/contact)', $result['content']);
        self::assertSame('https://shop.example/llms.txt', $result['url']);
    }

    public function testGenerateLlms_HandWrittenFileWithoutOverwrite_IsRefused(): void
    {
        $this->givenLlmsSources();
        $this->files->method('read')->willReturn(['content' => "# Written by hand\n", 'size' => 18, 'last_modified' => '', 'truncated' => false]);
        $this->files->expects(self::never())->method('write');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('not written by this module');

        $this->call($this->tools(), 'seo_generate_llms_txt', ['dry_run' => false]);
    }

    public function testGenerateLlms_HandWrittenFileInDryRun_SaysOverwriteIsNeeded(): void
    {
        $this->givenLlmsSources();
        $this->files->method('read')->willReturn(['content' => "# Written by hand\n", 'size' => 18, 'last_modified' => '', 'truncated' => false]);

        $result = $this->call($this->tools(), 'seo_generate_llms_txt');

        self::assertTrue($result['overwrite_needed']);
        self::assertSame("# Written by hand\n", $result['previous_content']);
    }

    public function testGenerateLlms_OurFile_IsReplacedWithTheSummaryOfTheHomePage(): void
    {
        $this->givenLlmsSources();
        $this->files->method('read')->willReturn(['content' => "# Old\n" . LlmsTxt::MARKER, 'size' => 10, 'last_modified' => '', 'truncated' => false]);
        $this->files->expects(self::once())->method('write')->with(RootFiles::LLMS, self::stringContains('> Home description.'));

        $result = $this->call($this->tools(), 'seo_generate_llms_txt', ['dry_run' => false]);

        self::assertTrue($result['written']);
    }

    public function testGenerateLlms_SummaryTooLong_IsRefused(): void
    {
        $this->repository->method('allShopIds')->willReturn([1]);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('cannot exceed 1000 characters');

        $this->call($this->tools(), 'seo_generate_llms_txt', ['summary' => str_repeat('a', 1001)]);
    }

    public function testUpdateMetaPage_UnknownPage_IsNotFound(): void
    {
        $this->repository->method('metaPage')->willReturn(null);

        $this->expectException(NotFoundException::class);

        $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 99, 'meta_title' => 'X']);
    }

    public function testUpdateMetaPage_TemplatePage_IsRefused(): void
    {
        $this->repository->method('metaPage')->willReturn(['page' => 'product', 'configurable' => false]);
        $this->writer->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('takes its texts from each product');

        $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 5, 'meta_title' => 'X']);
    }

    public function testUpdateMetaPage_NoField_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Nothing to change');

        $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 5]);
    }

    public function testUpdateMetaPage_UrlOfTheHomePage_IsRefused(): void
    {
        $this->repository->method('metaPage')->willReturn(['page' => 'index', 'configurable' => true]);
        $this->writer->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('The home page has no rewritten URL');

        $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 4, 'link_rewrite' => 'accueil']);
    }

    public function testUpdateMetaPage_UrlOfAnotherPage_IsAConflict(): void
    {
        $this->repository->method('metaPage')->willReturn(['page' => 'contact', 'configurable' => true]);
        $this->repository->method('metaUrlRewriteOwner')->willReturn('stores');
        $this->writer->expects(self::never())->method('update');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('already the one of the page "stores"');

        $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 7, 'link_rewrite' => 'magasins']);
    }

    public function testUpdateMetaPage_SameValues_WritesNothing(): void
    {
        $this->repository->method('metaPage')->willReturn(['page' => 'contact', 'configurable' => true]);
        $this->repository->method('metaPageTexts')->willReturn([1 => ['title' => 'Contact', 'description' => '', 'url_rewrite' => 'contact']]);
        $this->writer->expects(self::never())->method('update');

        $result = $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 7, 'meta_title' => ' Contact ']);

        self::assertFalse($result['changed']);
    }

    public function testUpdateMetaPage_NewTexts_AreWrittenOnThisShopWithTheOldValues(): void
    {
        $this->repository->method('metaPage')->willReturn(['page' => 'contact', 'configurable' => true]);
        $this->repository->method('metaPageTexts')->willReturn([1 => ['title' => 'Contact', 'description' => '', 'url_rewrite' => 'contact']]);
        $this->writer->expects(self::once())->method('update')->with(7, 1, [1 => ['title' => 'Contactez-nous', 'url_rewrite' => 'nous-contacter']])->willReturn(true);

        $result = $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 7, 'meta_title' => 'Contactez-nous', 'link_rewrite' => 'nous-contacter']);

        self::assertTrue($result['changed']);
        self::assertSame(['field' => 'meta_title', 'language' => 'fr', 'old' => 'Contact', 'new' => 'Contactez-nous'], $result['changes'][0]);
        self::assertStringContainsString('the old one (contact) no longer works', $result['notes'][0]);
    }

    public function testUpdateMetaPage_HtaccessNotRewritten_SaysTheTextsAreSaved(): void
    {
        $this->repository->method('metaPage')->willReturn(['page' => 'contact', 'configurable' => true]);
        $this->repository->method('metaPageTexts')->willReturn([1 => ['title' => 'Contact', 'description' => '', 'url_rewrite' => 'contact']]);
        $this->writer->method('update')->willReturn(false);

        $result = $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 7, 'meta_title' => 'Contactez-nous']);

        self::assertTrue($result['changed']);
        self::assertStringContainsString('The texts are saved', implode(' ', $result['notes']));
    }

    public function testGenerateLlms_DryRunOnAReadOnlyRoot_StillGivesTheContent(): void
    {
        $files = $this->createMock(RootFiles::class);
        $files->method('isWritable')->willReturn(false);
        $files->expects(self::never())->method('write');
        $this->files = $files;
        $this->givenLlmsSources();

        $result = $this->call($this->tools(), 'seo_generate_llms_txt', ['summary' => 'Une maison de test.']);

        self::assertFalse($result['writable']);
        self::assertStringContainsString('> Une maison de test.', $result['content']);
        self::assertContains('not_writable', array_column($result['warnings'], 'code'));
    }

    public function testGenerateLlms_WriteOnAReadOnlyRoot_IsRefused(): void
    {
        $files = $this->createMock(RootFiles::class);
        $files->method('isWritable')->willReturn(false);
        $files->expects(self::never())->method('write');
        $this->files = $files;
        $this->givenLlmsSources();

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('llms.txt cannot be written');

        $this->call($this->tools(), 'seo_generate_llms_txt', ['summary' => 'Une maison de test.', 'dry_run' => false]);
    }

    public function testUpdateMetaPage_TitleTooLongForTheColumn_IsRefused(): void
    {
        $this->repository->method('metaPage')->willReturn(['page' => 'contact', 'configurable' => true]);
        $this->writer->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('meta_title cannot exceed 128 characters');

        $this->call($this->tools(), 'seo_update_meta_page', ['page_id' => 7, 'meta_title' => str_repeat('a', 129)]);
    }

    public function testCheckAiCrawlerAccess_BlockedCrawler_IsReported(): void
    {
        $this->files->method('read')->willReturn([
            'content' => "User-agent: *\nDisallow: /cart\n\nUser-agent: GPTBot\nDisallow: /\n\nUser-agent: CCBot\nDisallow: /fr/3-\n",
            'size' => 80, 'last_modified' => '', 'truncated' => false,
        ]);
        $this->repository->method('sampleProductId')->willReturn(12);
        $this->repository->method('sampleCategoryId')->willReturn(3);

        $result = $this->call($this->tools(), 'seo_check_ai_crawler_access');

        $crawlers = array_column($result['crawlers'], null, 'name');
        self::assertSame([false, false, false], array_column($crawlers['GPTBot']['pages'], 'allowed'));
        self::assertSame([true, true, true], array_column($crawlers['ClaudeBot']['pages'], 'allowed'));
        self::assertSame(['*'], $crawlers['ClaudeBot']['group']);
        self::assertSame([true, true, false], array_column($crawlers['CCBot']['pages'], 'allowed'));
        $warnings = array_map(static fn (array $warning): string => $warning['code'] . ':' . ($warning['crawler'] ?? ''), $result['warnings']);
        self::assertContains('blocked_everywhere:GPTBot', $warnings);
        self::assertContains('blocks_categories:CCBot', $warnings);
    }

    public function testGetRobots_NoFile_SaysSo(): void
    {
        $this->files->method('read')->willReturn(null);

        $result = $this->call($this->tools(), 'seo_get_robots_txt');

        self::assertFalse($result['present']);
        self::assertSame('no_robots_txt', $result['warnings'][0]['code']);
    }

    private function givenLlmsSources(): void
    {
        $this->repository->method('allShopIds')->willReturn([1]);
        $this->repository->method('metaPages')->willReturn([['id_meta' => 4, 'page' => 'index', 'configurable' => true, 'title' => '', 'description' => 'Home description.', 'url_rewrite' => '']]);
        $this->repository->method('mainCategories')->willReturn([['id' => 3, 'name' => 'Soins', 'link_rewrite' => 'soins']]);
        $this->repository->method('cmsSeoRows')->willReturn([
            ['id' => 3, 'title' => 'CGV', 'head_seo_title' => '', 'meta_description' => '', 'link_rewrite' => 'cgv', 'content' => '', 'active' => true, 'indexation' => true],
        ]);
        $this->repository->method('cmsRoles')->willReturn([]);
    }

    private function tools(): SeoTools
    {
        return new SeoTools($this->repository, $this->files, $this->writer, $this->generator, $this->links(), $this->languages(), $this->createStub(ModuleLogger::class));
    }

    /**
     * @return list<ToolProviderInterface>
     */
    private function providers(): array
    {
        return [
            $this->tools(),
            new SeoAuditTools($this->createStub(SeoAuditService::class), $this->repository, $this->links(), $this->languages()),
            new SeoPageTools(
                $this->createStub(ShopFetcherFactory::class),
                $this->repository,
                $this->links(),
                $this->files,
                $this->createStub(ProductOffer::class),
                $this->languages()
            ),
        ];
    }

    private function links(): SeoLinks
    {
        $links = $this->createStub(SeoLinks::class);
        $links->method('home')->willReturn('https://shop.example/fr/');
        $links->method('product')->willReturn('https://shop.example/fr/soins/12-baume.html');
        $links->method('category')->willReturn('https://shop.example/fr/3-soins');
        $links->method('cms')->willReturn('https://shop.example/fr/content/3-cgv');
        $links->method('page')->willReturn('https://shop.example/fr/contact');

        return $links;
    }

    private function languages(): LanguageResolver
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('isoCode')->willReturn('fr');
        $languages->method('languages')->willReturn([['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français']]);

        return $languages;
    }
}
