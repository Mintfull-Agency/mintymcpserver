<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\ShopAdmin\CacheSettings;
use PHPUnit\Framework\TestCase;

final class CacheSettingsTest extends TestCase
{
    public function testDescribe_ProductionSettings_RaiseNoWarning(): void
    {
        $settings = CacheSettings::describe(
            [
                'PS_SMARTY_FORCE_COMPILE' => '0',
                'PS_SMARTY_CACHE' => '1',
                'PS_CSS_THEME_CACHE' => '1',
                'PS_JS_THEME_CACHE' => '1',
                'PS_MEDIA_SERVER_1' => 'static.example.com',
                'PS_MEDIA_SERVER_2' => '',
            ],
            false,
            true,
            'CacheMemcached',
            ['CacheMemcached' => true, 'CacheApc' => false]
        );

        self::assertSame('never', $settings['smarty']['template_compilation']);
        self::assertSame(['static.example.com'], $settings['media_servers']);
        self::assertSame(['CacheMemcached'], $settings['caching']['available_systems']);
        self::assertSame([], $settings['warnings']);
    }

    public function testDescribe_DevelopmentSettings_AreFlagged(): void
    {
        $settings = CacheSettings::describe(
            ['PS_SMARTY_FORCE_COMPILE' => '2', 'PS_SMARTY_CACHE' => '0', 'PS_DISABLE_OVERRIDES' => '1'],
            true,
            true,
            'CacheMemcached',
            ['CacheMemcached' => false]
        );

        self::assertSame(
            ['debug_mode_on', 'force_compilation', 'smarty_cache_off', 'overrides_disabled', 'ccc_css_off', 'ccc_js_off', 'cache_system_unavailable'],
            array_column($settings['warnings'], 'code')
        );
    }
}
