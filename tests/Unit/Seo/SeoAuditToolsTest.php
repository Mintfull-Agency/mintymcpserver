<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Seo\SeoAuditService;
use Mintfull\MintyMcpServer\Seo\SeoLinks;
use Mintfull\MintyMcpServer\Seo\SeoRepository;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\SeoAuditTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class SeoAuditToolsTest extends SeoTestCase
{
    private SeoAuditService&MockObject $audits;
    private SeoRepository&MockObject $repository;

    protected function setUp(): void
    {
        $this->audits = $this->createMock(SeoAuditService::class);
        $this->repository = $this->createMock(SeoRepository::class);
    }

    public function testAuditProducts_NoLanguage_AuditsEveryLanguageOfTheShop(): void
    {
        $this->audits->expects(self::once())->method('auditProducts')
            ->with(1, [1 => 'fr', 2 => 'en'], true, SeoAuditService::PRODUCT_CHECKS, 20, 0)
            ->willReturn(['entries' => [['id_product' => 3]], 'total' => 7, 'counts' => ['meta_title_missing' => 7]]);

        $result = $this->call($this->tools(), 'seo_audit_products');

        self::assertSame([1, 7, ['fr', 'en'], true], [$result['returned'], $result['total_count'], $result['languages'], $result['active']]);
    }

    public function testAuditCategories_OneLanguageAndChecks_AreNarrowed(): void
    {
        $this->audits->expects(self::once())->method('auditCategories')
            ->with(1, [1 => 'fr'], false, ['empty_category'], 5, 10)
            ->willReturn(['entries' => [], 'total' => 0, 'counts' => []]);

        $this->call($this->tools(), 'seo_audit_categories', ['language' => 'fr', 'active' => false, 'checks' => ['empty_category'], 'limit' => 5, 'offset' => 10]);
    }

    /**
     * @param mixed $checks
     */
    #[DataProvider('badChecks')]
    public function testChecks_BadValue_IsRefusedWithTheValidNames(mixed $checks, string $message): void
    {
        try {
            SeoAuditTools::checks(new Args(['checks' => $checks]), SeoAuditService::BRAND_CHECKS);
            self::fail('Expected a refusal');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString($message, $e->getMessage());
            self::assertStringContainsString('no_logo', (string) $e->hint());
        }
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function badChecks(): array
    {
        return [
            'not a list' => [['a' => 'no_logo'], 'non-empty list'],
            'empty' => [[], 'non-empty list'],
            'string' => ['no_logo', 'non-empty list'],
            'unknown name' => [['no_logo', 'meta_title_duplicate'], 'Unknown checks: meta_title_duplicate'],
            'not strings' => [[1], 'Unknown checks: 1'],
        ];
    }

    public function testAuditProducts_LimitOverTheMaximum_IsRefused(): void
    {
        $this->audits->expects(self::never())->method('auditProducts');

        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools(), 'seo_audit_products', ['limit' => 500]);
    }

    public function testAuditCompleteness_MaxScoreOutOfRange_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools(), 'seo_audit_product_completeness', ['max_score' => 101]);
    }

    public function testAuditStorePolicies_Shop_ReportsEachPolicyAndTheCheckout(): void
    {
        \Configuration::$values['PS_CONDITIONS_CMS_ID'] = 3;
        \Configuration::$values['PS_CONDITIONS'] = 0;
        $this->repository->method('cmsSeoRows')->willReturn([
            ['id' => 3, 'title' => 'CGV', 'head_seo_title' => '', 'meta_description' => '', 'link_rewrite' => 'cgv', 'content' => str_repeat('mot ', 400), 'active' => true, 'indexation' => true],
            ['id' => 4, 'title' => 'Livraison', 'head_seo_title' => '', 'meta_description' => '', 'link_rewrite' => 'livraison', 'content' => '<p>3 jours.</p>', 'active' => false, 'indexation' => true],
        ]);
        $this->repository->method('cmsRoles')->willReturn([]);

        $result = $this->call($this->tools(), 'seo_audit_store_policies');

        $pages = array_column($result['pages'], null, 'type');
        self::assertSame(['setting', 3, 400], [$pages['terms']['matched_by'], $pages['terms']['page_id'], $pages['terms']['word_count']]);
        self::assertSame('https://shop.example/fr/content/3-cgv', $pages['terms']['url']);
        self::assertFalse($pages['privacy']['found']);
        self::assertSame(['terms_required' => false, 'terms_page_id' => 3], $result['checkout']);
        $codes = array_map(static fn (array $warning): string => $warning['code'] . ':' . $warning['type'], $result['warnings']);
        self::assertSame(['page_missing:legal_notice', 'page_hidden:shipping', 'page_too_short:shipping', 'page_missing:returns', 'page_missing:privacy', 'terms_not_required:terms'], $codes);
    }

    private function tools(): SeoAuditTools
    {
        $links = $this->createStub(SeoLinks::class);
        $links->method('cms')->willReturn('https://shop.example/fr/content/3-cgv');
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('isoCode')->willReturn('fr');
        $languages->method('languages')->willReturn([
            ['id_lang' => 1, 'iso_code' => 'fr', 'name' => 'Français'],
            ['id_lang' => 2, 'iso_code' => 'en', 'name' => 'English'],
        ]);

        return new SeoAuditTools($this->audits, $this->repository, $links, $languages);
    }
}
