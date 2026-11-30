<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\PageAnalyzer;
use Mintfull\MintyMcpServer\Tool\SeoPageTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageAnalyzerTest extends TestCase
{
    private const PAGE = <<<'HTML'
        <!doctype html>
        <html lang="fr"><head>
        <title>  Baume démaquillant | Boutique  </title>
        <meta name="description" content="Un baume fondant.">
        <meta name="robots" content="index,follow">
        <link rel="canonical" href="/fr/baume.html">
        <link rel="alternate" hreflang="fr" href="https://shop.example/fr/baume.html">
        <link rel="alternate" hreflang="en" href="https://shop.example/en/balm.html">
        <script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Organization","name":"Shop"},{"@type":"Product","name":"Baume"}]}</script>
        <script type="application/ld+json">{not json</script>
        </head><body>
        <h1>Baume démaquillant</h1><h2>Composition</h2><h3>Conseils</h3>
        <img src="/a.jpg" alt="Baume"><img src="/b.jpg"><img src="/c.jpg" alt="">
        <a href="/fr/2-soins">Soins</a> <a href="https://other.example/">Ailleurs</a>
        <a href="#top">Haut</a> <a href="mailto:x@shop.example">Mail</a> <a href="/fr/2-soins#avis">Soins encore</a>
        <script>var hidden = "these words do not count";</script>
        <p>Un baume qui fond sur la peau.</p>
        </body></html>
        HTML;

    public function testAnalyze_Page_ReadsWhatSearchEnginesRead(): void
    {
        $page = PageAnalyzer::analyze(self::PAGE, 'https://shop.example/fr/baume.html');

        self::assertSame('Baume démaquillant | Boutique', $page['title']);
        self::assertSame('Un baume fondant.', $page['meta_description']);
        self::assertSame('index,follow', $page['meta_robots']);
        self::assertSame('https://shop.example/fr/baume.html', $page['canonical']);
        self::assertCount(2, $page['hreflang']);
        self::assertSame([1, 2, 3], array_column($page['headings'], 'level'));
        self::assertSame(['count' => 3, 'without_alt' => 2, 'without_alt_sources' => ['/b.jpg', '/c.jpg']], $page['images']);
        self::assertSame(['https://shop.example/fr/2-soins', 'https://other.example/'], $page['links']);
        self::assertSame(['Organization', 'Product'], array_column($page['json_ld'], '@type'));
        self::assertSame(1, $page['json_ld_errors']);
        self::assertSame(17, $page['word_count']);
    }

    #[DataProvider('robots')]
    public function testIsNoindex_Directives_AreRead(?string $directives, ?string $robot, bool $expected): void
    {
        self::assertSame($expected, PageAnalyzer::isNoindex($directives, $robot));
    }

    /**
     * @return array<string, array{?string, ?string, bool}>
     */
    public static function robots(): array
    {
        return [
            'absent' => [null, null, false],
            'noindex' => ['NOINDEX, follow', null, true],
            'none' => ['none', null, true],
            'nofollow only' => ['index, nofollow', null, false],
            'for one robot' => ['GPTBot: noindex', 'GPTBot', true],
            'for another robot' => ['GPTBot: noindex', 'ClaudeBot', false],
        ];
    }

    public function testPageWarnings_PoorPage_ListsItsProblems(): void
    {
        $page = PageAnalyzer::analyze('<html><head><meta name="robots" content="noindex"><link rel="canonical" href="https://shop.example/other"></head><body><img src="x.jpg"></body></html>', 'https://shop.example/page');

        $codes = array_column(SeoPageTools::pageWarnings($page, 0, 'https://shop.example/page', null, 2), 'code');

        self::assertSame(['no_title', 'no_meta_description', 'no_h1', 'canonical_elsewhere', 'noindex', 'missing_hreflang', 'images_without_alt'], $codes);
    }
}
