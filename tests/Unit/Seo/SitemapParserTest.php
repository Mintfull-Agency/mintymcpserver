<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo;

use Mintfull\MintyMcpServer\Seo\SitemapParser;
use PHPUnit\Framework\TestCase;

final class SitemapParserTest extends TestCase
{
    public function testParse_Index_ListsItsSitemaps(): void
    {
        $xml = '<?xml version="1.0"?><sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            . '<sitemap><loc>https://shop.example/1_fr_0_sitemap.xml</loc></sitemap><sitemap><loc> https://shop.example/1_en_0_sitemap.xml </loc></sitemap></sitemapindex>';

        self::assertSame(
            ['type' => 'index', 'locations' => ['https://shop.example/1_fr_0_sitemap.xml', 'https://shop.example/1_en_0_sitemap.xml']],
            SitemapParser::parse($xml)
        );
    }

    public function testParse_UrlSet_ListsItsAddresses(): void
    {
        $xml = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">'
            . '<url><loc>https://shop.example/fr/</loc><image:image><image:loc>https://shop.example/1.jpg</image:loc></image:image></url>'
            . '<url><loc>https://shop.example/fr/2-soins</loc></url></urlset>';

        self::assertSame(['type' => 'urlset', 'locations' => ['https://shop.example/fr/', 'https://shop.example/fr/2-soins']], SitemapParser::parse($xml));
    }

    public function testParse_ExternalEntity_IsNeverLoaded(): void
    {
        $xml = '<?xml version="1.0"?><!DOCTYPE urlset [<!ENTITY x SYSTEM "file:///etc/passwd">]>'
            . '<urlset><url><loc>&x;</loc></url></urlset>';

        $result = SitemapParser::parse($xml);

        self::assertStringNotContainsString('root:', implode('', $result['locations']));
    }

    public function testParse_NotASitemap_IsInvalid(): void
    {
        self::assertSame('invalid', SitemapParser::parse('<html><body>404</body></html>')['type']);
        self::assertSame('invalid', SitemapParser::parse('')['type']);
    }

    public function testSample_LongList_IsSpreadEvenly(): void
    {
        $items = array_map('strval', range(0, 99));

        self::assertSame(['0', '25', '50', '75'], SitemapParser::sample($items, 4));
        self::assertSame(['0', '1'], SitemapParser::sample(['0', '1'], 10));
        self::assertSame([], SitemapParser::sample($items, 0));
    }
}
