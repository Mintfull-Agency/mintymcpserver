<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\OwnSettings;
use Mintfull\MintyMcpServer\Shipping\ShippingPreferences;
use Mintfull\MintyMcpServer\ShopAdmin\MenuRepository;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OwnSettingsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideKeys(): iterable
    {
        yield 'main menu' => [MenuRepository::ITEMS_KEY, true];
        yield 'translation style' => [TranslationGuidelines::STYLE, true];
        yield 'translation glossary' => [TranslationGuidelines::GLOSSARY, true];
        yield 'terms kept' => [TranslationGuidelines::KEEP, true];
        yield 'lower case label' => [strtolower(TranslationGuidelines::STYLE), true];
        yield 'key of another module' => ['PS_SHOP_NAME', false];
        yield 'credential of another module' => ['PAYPAL_CLIENT_ID', false];
        yield 'empty label' => ['', false];
    }

    #[DataProvider('provideKeys')]
    public function testContains_Key_TellsWhetherTheModuleOwnsIt(string $key, bool $owned): void
    {
        self::assertSame($owned, OwnSettings::contains($key));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideShownKeys(): iterable
    {
        yield 'own setting' => [MenuRepository::ITEMS_KEY, true];
        foreach (ShippingPreferences::KEYS as $argument => $key) {
            yield 'shipping preference ' . $argument => [$key, true];
        }
        yield 'lower case shipping key' => ['ps_shipping_free_price', true];
        yield 'other shipping key' => ['PS_SHIPPING_METHOD', false];
        yield 'core key' => ['PS_SHOP_NAME', false];
        yield 'credential of another module' => ['PAYPAL_CLIENT_ID', false];
    }

    #[DataProvider('provideShownKeys')]
    public function testIsShown_Key_ShowsOwnSettingsAndShippingPreferencesOnly(string $key, bool $shown): void
    {
        self::assertSame($shown, OwnSettings::isShown($key));
    }
}
