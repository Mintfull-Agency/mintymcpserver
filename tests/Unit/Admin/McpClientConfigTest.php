<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Admin;

use Mintfull\MintyMcpServer\Admin\McpClientConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class McpClientConfigTest extends TestCase
{
    /** Bare TOML key that Codex accepts as a server name. */
    private const SERVER_NAME = '/^[a-z0-9_-]+$/';

    /** TOML basic string: no raw control character, only the escapes the spec defines. */
    private const TOML_BASIC_STRING = '/^"(?:[^"\\\\\x00-\x08\x0A-\x1F\x7F]|\\\\[btnfr"\\\\]|\\\\u[0-9A-F]{4}|\\\\U[0-9A-F]{8})*"$/';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideShopNames(): iterable
    {
        yield 'plain name' => ['Ma boutique', 'ma-boutique'];
        yield 'accented name' => ['Boutique Éolys à Lyon', 'boutique-eolys-a-lyon'];
        yield 'letters without decomposition' => ['L\'Œil & Cie Straße', 'l-oeil-cie-strasse'];
        yield 'leading and trailing separators' => ['  --Shop!--  ', 'shop'];
        yield 'underscore kept' => ['shop_2', 'shop_2'];
        yield 'Latin part of a mixed name' => ['Boutique 東京', 'boutique'];
        yield 'fully non-Latin name' => ['東京ショップ', McpClientConfig::FALLBACK_NAME];
        yield 'symbols only' => ['★ & ★', McpClientConfig::FALLBACK_NAME];
        yield 'empty name' => ['', McpClientConfig::FALLBACK_NAME];
    }

    #[DataProvider('provideShopNames')]
    public function testSlug_ShopName_GivesAnAsciiServerName(string $shopName, string $expected): void
    {
        $slug = McpClientConfig::slug($shopName);

        self::assertSame($expected, $slug);
        self::assertMatchesRegularExpression(self::SERVER_NAME, $slug);
    }

    /**
     * @return iterable<string, array{int, array<int, string>, string}>
     */
    public static function provideShops(): iterable
    {
        yield 'single shop' => [1, [1 => 'Éolys'], 'eolys'];
        yield 'shop missing from the list' => [3, [1 => 'Éolys'], McpClientConfig::FALLBACK_NAME];
        yield 'multistore, distinct names' => [2, [1 => 'Éolys', 2 => 'Torriden'], 'torriden'];
        yield 'multistore, same name: first shop' => [1, [1 => 'Éolys', 2 => 'EOLYS', 3 => 'Torriden'], 'eolys-1'];
        yield 'multistore, same name: second shop' => [2, [1 => 'Éolys', 2 => 'EOLYS', 3 => 'Torriden'], 'eolys-2'];
        yield 'multistore, same name: other shop untouched' => [3, [1 => 'Éolys', 2 => 'EOLYS', 3 => 'Torriden'], 'torriden'];
        yield 'multistore, names without Latin letters' => [2, [1 => '東京', 2 => 'ショップ'], 'prestashop-2'];
    }

    /**
     * @param array<int, string> $shopNames
     */
    #[DataProvider('provideShops')]
    public function testServerName_ShopsOfTheInstallation_NameIsUniquePerShop(int $idShop, array $shopNames, string $expected): void
    {
        self::assertSame($expected, McpClientConfig::serverName($idShop, $shopNames));
    }

    public function testCodexConfig_KeyAccess_GivesTheConfigTomlBlock(): void
    {
        $block = McpClientConfig::codexConfig('my-shop', 'https://shop.example/module/mintymcpserver/mcp', 'Bearer mcp_abc123');

        self::assertSame(
            "[mcp_servers.my-shop]\n"
            . "url = \"https://shop.example/module/mintymcpserver/mcp\"\n"
            . 'http_headers = { "Authorization" = "Bearer mcp_abc123" }',
            $block
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideValues(): iterable
    {
        yield 'URL with query string' => ['https://shop.example/index.php?fc=module&module=mintymcpserver&controller=mcp'];
        yield 'accented host' => ['https://boutique-été.example/mcp'];
        yield 'quote and backslash' => ['Bearer a"b\\c'];
        yield 'line breaks and tab' => ["a\nb\r\tc"];
        yield 'other control characters' => ["a\x00b\x1Bc\x7Fd"];
    }

    #[DataProvider('provideValues')]
    public function testTomlString_AnyValue_IsAValidBasicStringThatReadsBack(string $value): void
    {
        $string = McpClientConfig::tomlString($value);

        self::assertMatchesRegularExpression(self::TOML_BASIC_STRING, $string);
        // The escapes produced are a subset of the JSON ones, with the same meaning.
        self::assertSame($value, json_decode($string, false, 512, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('provideValues')]
    public function testCodexConfig_AnyValue_ParsesBackLineByLine(string $value): void
    {
        $lines = explode("\n", McpClientConfig::codexConfig('shop', $value, $value));

        self::assertCount(3, $lines);
        self::assertSame('[mcp_servers.shop]', $lines[0]);
        self::assertSame(1, preg_match('/^url = (".*")$/', $lines[1], $url));
        self::assertSame(1, preg_match('/^http_headers = \{ "Authorization" = (".*") \}$/', $lines[2], $header));
        foreach ([$url[1], $header[1]] as $string) {
            self::assertMatchesRegularExpression(self::TOML_BASIC_STRING, $string);
            self::assertSame($value, json_decode($string, false, 512, JSON_THROW_ON_ERROR));
        }
    }
}
