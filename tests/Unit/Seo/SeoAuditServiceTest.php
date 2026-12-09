<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\SeoAuditService;
use Mintfull\MintyMcpServer\Seo\SeoRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SeoAuditServiceTest extends TestCase
{
    private SeoRepository&MockObject $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(SeoRepository::class);
    }

    protected function tearDown(): void
    {
        \Configuration::$values = ['PS_LANG_DEFAULT' => 1, 'PS_CURRENCY_DEFAULT' => 1, 'PS_ALLOW_HTML_IFRAME' => 0];
    }

    public function testAuditProducts_SeveralProducts_PaginatesAndCountsEverything(): void
    {
        $this->repository->method('productDuplicates')->willReturnCallback(
            static fn (int $idShop, int $idLang, bool $active, string $column): array => 'meta_title' === $column ? ['baume' => true] : []
        );
        $this->repository->expects(self::once())->method('productSeoBatch')->with(1, 1, true, 0, 500)->willReturn([
            self::product(1, 'Baume', str_repeat('a', 100)),
            self::product(2, 'baume ', str_repeat('a', 100)),
            self::product(3, 'Fine title', str_repeat('a', 100), str_repeat('mot ', 200)),
            self::product(4, '', ''),
        ]);

        $result = (new SeoAuditService($this->repository))->auditProducts(1, [1 => 'fr'], true, SeoAuditService::PRODUCT_CHECKS, 1, 1);

        self::assertSame(3, $result['total']);
        self::assertSame([2], array_column($result['entries'], 'id_product'));
        self::assertSame('fr', $result['entries'][0]['language']);
        self::assertSame(['meta_title_missing' => 1, 'meta_title_duplicate' => 2, 'meta_description_missing' => 1, 'description_missing' => 1, 'description_too_short' => 2], $result['counts']);
    }

    public function testAuditProducts_ChecksGiven_OnlyThoseAreReported(): void
    {
        $this->repository->method('productDuplicates')->willReturn([]);
        $this->repository->method('productSeoBatch')->willReturn([self::product(1, '', ''), self::product(2, 'Title', str_repeat('a', 100))]);

        $result = (new SeoAuditService($this->repository))->auditProducts(1, [1 => 'fr'], true, ['meta_description_missing'], 20, 0);

        self::assertSame(1, $result['total']);
        self::assertSame([['check' => 'meta_description_missing', 'value' => '']], $result['entries'][0]['issues']);
    }

    public function testAuditProducts_DisabledProducts_FlagsThoseAnsweringAnErrorOncePerProduct(): void
    {
        $this->repository->method('productDuplicates')->willReturn([]);
        $text = str_repeat('mot ', 200);
        $this->repository->method('productSeoBatch')->willReturn([
            self::product(1, 'One', str_repeat('a', 100), $text, 'default'),
            self::product(2, 'Two', str_repeat('a', 100), $text, '410'),
            self::product(3, 'Three', str_repeat('a', 100), $text, '301-category'),
            self::product(4, 'Four', str_repeat('a', 100), $text, '200-displayed'),
            self::product(5, 'Five', str_repeat('a', 100), $text, '404-displayed'),
        ]);

        $result = (new SeoAuditService($this->repository))->auditProducts(1, [1 => 'fr', 2 => 'en'], false, ['disabled_without_redirect'], 20, 0, '404');

        // Judged on the first language only: the redirect is the same in every language.
        self::assertSame(['disabled_without_redirect' => 3], $result['counts']);
        self::assertSame([1, 2, 5], array_column($result['entries'], 'id_product'));
        self::assertSame(['fr', 'fr', 'fr'], array_column($result['entries'], 'language'));
        self::assertSame('404 (shop default)', $result['entries'][0]['issues'][0]['value']);
        self::assertSame('410', $result['entries'][1]['issues'][0]['value']);
    }

    public function testAuditProducts_ShopDefaultRedirectsToTheCategory_DefaultProductsAreFine(): void
    {
        $this->repository->method('productDuplicates')->willReturn([]);
        $this->repository->method('productSeoBatch')->willReturn([self::product(1, 'One', str_repeat('a', 100), '<p>x</p>', 'default')]);

        $result = (new SeoAuditService($this->repository))->auditProducts(1, [1 => 'fr'], false, ['disabled_without_redirect'], 20, 0, '301-category');

        self::assertSame(0, $result['total']);
    }

    public function testAuditProducts_EnabledProducts_AreNeverFlaggedForTheirRedirect(): void
    {
        $this->repository->method('productDuplicates')->willReturn([]);
        $this->repository->method('productSeoBatch')->willReturn([self::product(1, 'One', str_repeat('a', 100), '<p>x</p>', '404')]);

        $result = (new SeoAuditService($this->repository))->auditProducts(1, [1 => 'fr'], true, ['disabled_without_redirect'], 20, 0, '404');

        self::assertSame(0, $result['total']);
    }

    public function testAuditCategories_DisplayedWithoutProducts_IsEmpty(): void
    {
        $this->repository->method('categorySeoRows')->willReturn([
            ['id' => 4, 'name' => 'Soins', 'active' => true, 'meta_title' => 'Soins', 'meta_description' => str_repeat('d', 100), 'link_rewrite' => 'soins', 'description' => str_repeat('mot ', 60), 'products' => 0],
            ['id' => 5, 'name' => 'Visage', 'active' => true, 'meta_title' => 'Visage', 'meta_description' => str_repeat('e', 100), 'link_rewrite' => 'soins', 'description' => str_repeat('mot ', 60), 'products' => 3],
        ]);

        $result = (new SeoAuditService($this->repository))->auditCategories(1, [1 => 'fr'], true, SeoAuditService::CATEGORY_CHECKS, 20, 0);

        self::assertSame(['link_rewrite_duplicate' => 2, 'empty_category' => 1], $result['counts']);
    }

    public function testAuditCmsPages_SeoTitle_FallsBackToTheTitle(): void
    {
        $this->repository->method('cmsSeoRows')->willReturn([
            ['id' => 1, 'title' => str_repeat('t', 80), 'head_seo_title' => 'Short SEO title', 'meta_description' => str_repeat('x', 100), 'link_rewrite' => 'a', 'content' => str_repeat('mot ', 200), 'active' => true, 'indexation' => true],
            ['id' => 2, 'title' => str_repeat('t', 80), 'head_seo_title' => '', 'meta_description' => str_repeat('d', 100), 'link_rewrite' => 'b', 'content' => str_repeat('mot ', 200), 'active' => true, 'indexation' => false],
        ]);

        $result = (new SeoAuditService($this->repository))->auditCmsPages(1, [1 => 'fr'], SeoAuditService::CMS_CHECKS, 20, 0);

        self::assertSame([2], array_column($result['entries'], 'page_id'));
        self::assertSame(['meta_title_too_long', 'not_indexable'], array_column($result['entries'][0]['issues'], 'check'));
    }

    public function testAuditBrands_DisabledBrandWithProducts_IsReported(): void
    {
        $this->repository->method('brandRows')->willReturn([
            ['id' => 3, 'name' => 'Mintfull', 'active' => false, 'meta_title' => 'Mintfull', 'meta_description' => str_repeat('d', 100), 'description' => str_repeat('mot ', 60), 'products' => 12],
        ]);
        $logoChecks = 0;
        $service = new SeoAuditService($this->repository, static function (int $id) use (&$logoChecks): bool {
            ++$logoChecks;

            return false;
        });

        $result = $service->auditBrands(1, [1 => 'fr', 2 => 'en'], SeoAuditService::BRAND_CHECKS, 20, 0);

        self::assertSame(['no_logo' => 2, 'inactive_with_products' => 2], $result['counts']);
        self::assertSame(1, $logoChecks);
        self::assertSame(12, $result['entries'][0]['issues'][1]['value']);
    }

    public function testAuditCompleteness_Catalogue_LeastCompleteFirstWithAverage(): void
    {
        \Configuration::$values['PS_STOCK_MANAGEMENT'] = 1;
        $this->repository->method('completenessBatch')->willReturn([
            self::complete(1, ['mpn' => '']),
            self::complete(2, ['mpn' => '', 'id_manufacturer' => 0, 'quantity' => 0, 'out_of_stock' => 0]),
            self::complete(3, []),
        ]);

        $result = (new SeoAuditService($this->repository))->auditCompleteness(1, 1, true, 90, 20, 0);

        self::assertSame([2, 1], array_column($result['entries'], 'id_product'));
        self::assertSame([63, 88], array_column($result['entries'], 'score'));
        self::assertSame(2, $result['total']);
        self::assertSame(3, $result['audited']);
        self::assertSame(84, $result['average_score']);
    }

    /**
     * @return array{id: int, name: string, meta_title: string, meta_description: string, link_rewrite: string, description: string, redirect_type: string}
     */
    private static function product(int $id, string $title, string $description, string $text = '<p>Few words</p>', string $redirect = 'default'): array
    {
        return ['id' => $id, 'name' => 'P' . $id, 'meta_title' => $title, 'meta_description' => $description, 'link_rewrite' => 'p-' . $id, 'description' => '' === $title ? '' : $text, 'redirect_type' => $redirect];
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{id: int, name: string, id_manufacturer: int, ean13: string, upc: string, isbn: string, mpn: string, features: int, images: int, description: string, price: float, quantity: int, out_of_stock: int}
     */
    private static function complete(int $id, array $overrides): array
    {
        /** @var array{id: int, name: string, id_manufacturer: int, ean13: string, upc: string, isbn: string, mpn: string, features: int, images: int, description: string, price: float, quantity: int, out_of_stock: int} */
        return $overrides + [
            'id' => $id, 'name' => 'P' . $id, 'id_manufacturer' => 2, 'ean13' => '3760000000017', 'upc' => '', 'isbn' => '', 'mpn' => 'M',
            'features' => 3, 'images' => 2, 'description' => str_repeat('mot ', 150), 'price' => 10.0, 'quantity' => 4, 'out_of_stock' => 2,
        ];
    }
}
