<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\OwnSettings;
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
}
