<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

/**
 * The settings of Advanced Parameters > Performance for one shop, read from the configuration
 * keys and the constants the back-office form handlers use, with what slows the storefront.
 */
class CacheSettings
{
    public const COMPILATION = [0 => 'never', 1 => 'if_updated', 2 => 'force'];

    /** PHP extension each caching system needs. */
    private const EXTENSIONS = ['CacheMemcache' => 'memcache', 'CacheMemcached' => 'memcached', 'CacheApc' => 'apcu', 'CacheXcache' => 'xcache'];

    private const KEYS = [
        'PS_SMARTY_FORCE_COMPILE', 'PS_SMARTY_CACHE', 'PS_SMARTY_CACHING_TYPE', 'PS_SMARTY_CLEAR_CACHE', 'PS_SMARTY_LOCAL',
        'PS_CSS_THEME_CACHE', 'PS_JS_THEME_CACHE', 'PS_HTACCESS_CACHE_CONTROL', 'PS_DISABLE_OVERRIDES',
        'PS_MEDIA_SERVER_1', 'PS_MEDIA_SERVER_2', 'PS_MEDIA_SERVER_3',
    ];

    /**
     * @return array<string, mixed>
     */
    public function read(int $idShop): array
    {
        $values = [];
        foreach (self::KEYS as $key) {
            $values[$key] = \Configuration::get($key, null, null, $idShop);
        }
        $system = defined('_PS_CACHING_SYSTEM_') ? (string) constant('_PS_CACHING_SYSTEM_') : '';
        $loaded = [];
        foreach (self::EXTENSIONS as $class => $extension) {
            $loaded[$class] = extension_loaded($extension);
        }

        return self::describe(
            $values,
            defined('_PS_MODE_DEV_') && (bool) constant('_PS_MODE_DEV_'),
            defined('_PS_CACHE_ENABLED_') && (bool) constant('_PS_CACHE_ENABLED_'),
            $system,
            $loaded
        );
    }

    /**
     * @param array<string, mixed> $values configuration values by key
     * @param array<string, bool> $loaded whether the extension of each caching system is loaded
     *
     * @return array<string, mixed>
     */
    public static function describe(array $values, bool $debug, bool $cacheEnabled, string $system, array $loaded): array
    {
        $compile = self::COMPILATION[(int) ($values['PS_SMARTY_FORCE_COMPILE'] ?? 1)] ?? 'if_updated';
        $settings = [
            'smarty' => [
                'template_compilation' => $compile,
                'cache' => (bool) ($values['PS_SMARTY_CACHE'] ?? false),
                'caching_type' => (string) ($values['PS_SMARTY_CACHING_TYPE'] ?? 'filesystem'),
                'clear_cache' => (string) ($values['PS_SMARTY_CLEAR_CACHE'] ?? 'everytime'),
                'multi_front_optimization' => (bool) ($values['PS_SMARTY_LOCAL'] ?? false),
            ],
            'debug' => [
                'debug_mode' => $debug,
                'disable_overrides' => (bool) ($values['PS_DISABLE_OVERRIDES'] ?? false),
            ],
            'ccc' => [
                'smart_cache_css' => (bool) ($values['PS_CSS_THEME_CACHE'] ?? false),
                'smart_cache_js' => (bool) ($values['PS_JS_THEME_CACHE'] ?? false),
                'apache_optimization' => (bool) ($values['PS_HTACCESS_CACHE_CONTROL'] ?? false),
            ],
            'media_servers' => array_values(array_filter(array_map(
                static fn (string $key): string => trim((string) ($values[$key] ?? '')),
                ['PS_MEDIA_SERVER_1', 'PS_MEDIA_SERVER_2', 'PS_MEDIA_SERVER_3']
            ))),
            'caching' => [
                'use_cache' => $cacheEnabled,
                'caching_system' => '' === $system ? null : $system,
                'available_systems' => array_keys(array_filter($loaded)),
                'scope' => 'Use cache and the caching system are set in app/config/parameters.php for the whole installation.',
            ],
        ];

        return $settings + ['warnings' => self::warnings($settings, $system, $loaded)];
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, bool> $loaded
     *
     * @return list<array{code: string, why: string}>
     */
    private static function warnings(array $settings, string $system, array $loaded): array
    {
        $checks = [
            'debug_mode_on' => [$settings['debug']['debug_mode'], 'Debug mode is on: slower pages and error details shown to visitors. Turn it off in production.'],
            'force_compilation' => ['force' === $settings['smarty']['template_compilation'], 'Templates are compiled on every page: only for theme development.'],
            'smarty_cache_off' => [!$settings['smarty']['cache'], 'The Smarty cache is off: every page is rebuilt from scratch.'],
            'overrides_disabled' => [$settings['debug']['disable_overrides'], 'Overrides are disabled: modules relying on them do not work as installed.'],
            'ccc_css_off' => [!$settings['ccc']['smart_cache_css'], 'CSS files are not combined: more requests per page.'],
            'ccc_js_off' => [!$settings['ccc']['smart_cache_js'], 'JavaScript files are not combined: more requests per page.'],
            'cache_system_unavailable' => [
                $settings['caching']['use_cache'] && isset($loaded[$system]) && !$loaded[$system],
                'The cache is on but the PHP extension of its caching system is not loaded.',
            ],
        ];
        $warnings = [];
        foreach ($checks as $code => [$raised, $why]) {
            if ($raised) {
                $warnings[] = ['code' => $code, 'why' => $why];
            }
        }

        return $warnings;
    }
}
