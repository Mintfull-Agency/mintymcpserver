<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Admin;

/**
 * Cache-busting suffix for the back-office CSS and JS of the module.
 *
 * The back office appends only the PrestaShop version to asset URLs, so after a module upgrade
 * the browser keeps the previous file until the shop itself is upgraded. A short hash of each
 * file's content changes the URL as soon as the file changes, and only then.
 */
final class AssetVersions
{
    /** Files loaded by the back-office templates, relative to the module directory */
    public const FILES = [
        'views/css/admin.css',
        'views/css/dropped-images.css',
        'views/js/admin-rights.js',
        'views/js/dropped-images.js',
    ];

    private const MISSING = 'missing';

    /**
     * @return array<string, string> relative path => version
     */
    public static function forModule(string $moduleDir): array
    {
        $versions = [];
        foreach (self::FILES as $file) {
            $hash = is_file($moduleDir . '/' . $file) ? hash_file('crc32b', $moduleDir . '/' . $file) : false;
            $versions[$file] = false === $hash ? self::MISSING : $hash;
        }

        return $versions;
    }

    public static function moduleDir(): string
    {
        return dirname(__DIR__, 2);
    }
}
