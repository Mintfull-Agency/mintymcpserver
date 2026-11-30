<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Admin;

use Mintfull\MintyMcpServer\Admin\AssetVersions;
use PHPUnit\Framework\TestCase;

final class AssetVersionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mintymcpserver-assets-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/views/css', 0777, true);
        mkdir($this->dir . '/views/js', 0777, true);
        foreach (AssetVersions::FILES as $file) {
            file_put_contents($this->dir . '/' . $file, 'body {}');
        }
    }

    protected function tearDown(): void
    {
        foreach (AssetVersions::FILES as $file) {
            if (is_file($this->dir . '/' . $file)) {
                unlink($this->dir . '/' . $file);
            }
        }
        foreach (['/views/css', '/views/js', '/views', ''] as $subDir) {
            if (is_dir($this->dir . $subDir)) {
                rmdir($this->dir . $subDir);
            }
        }
    }

    public function testForModule_EveryFile_HasAShortHexVersion(): void
    {
        $versions = AssetVersions::forModule($this->dir);

        self::assertSame(AssetVersions::FILES, array_keys($versions));
        foreach ($versions as $version) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/', $version);
        }
    }

    public function testForModule_FileChanged_VersionChangesForThatFileOnly(): void
    {
        $before = AssetVersions::forModule($this->dir);
        file_put_contents($this->dir . '/views/css/admin.css', 'body { color: red; }');
        $after = AssetVersions::forModule($this->dir);

        self::assertNotSame($before['views/css/admin.css'], $after['views/css/admin.css']);
        self::assertSame($before['views/js/admin-rights.js'], $after['views/js/admin-rights.js']);
    }

    public function testForModule_MissingFile_DoesNotFail(): void
    {
        unlink($this->dir . '/views/js/dropped-images.js');

        self::assertSame('missing', AssetVersions::forModule($this->dir)['views/js/dropped-images.js']);
    }

    public function testModuleFiles_EveryListedFileShipsWithTheModule(): void
    {
        foreach (AssetVersions::forModule(AssetVersions::moduleDir()) as $file => $version) {
            self::assertNotSame('missing', $version, $file . ' is listed but not shipped');
        }
    }

    public function testTemplates_EveryModuleAssetGoesThroughTheVersionedUrl(): void
    {
        $templates = glob(AssetVersions::moduleDir() . '/views/templates/admin/*.twig') ?: [];
        self::assertNotEmpty($templates);

        foreach ($templates as $template) {
            $source = (string) file_get_contents($template);
            if (str_ends_with($template, '/_assets.html.twig')) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression(
                "~asset\\('\\.\\./modules/mintymcpserver/~",
                $source,
                basename($template) . ' loads a module asset without its version: use assets.url()'
            );
            preg_match_all("~assets\\.url\\('([^']+)'~", $source, $matches);
            foreach ($matches[1] as $file) {
                self::assertContains($file, AssetVersions::FILES, basename($template) . ' loads ' . $file . ', missing from AssetVersions::FILES');
            }
        }
    }
}
