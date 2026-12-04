<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog\Images;

use Mintfull\MintyMcpServer\Catalog\Images\ThumbnailGenerator;
use PHPUnit\Framework\TestCase;
use PrestaShop\PrestaShop\Core\Image\ImageFormatConfiguration;

/**
 * The resize loop run on PrestaShop 8, whose core ImageGenerator cannot be built from the MCP endpoint
 * (the stub ImageGenerator has no constructor, as on 8.0).
 */
final class ThumbnailGeneratorTest extends TestCase
{
    private const SOURCE = '/img/p/1/2/12.jpg';

    protected function setUp(): void
    {
        \ImageManager::$resized = [];
        \ImageManager::$result = true;
        ImageFormatConfiguration::$formats = ['jpg'];
        \Configuration::$values['PS_HIGHT_DPI'] = 0;
    }

    protected function tearDown(): void
    {
        unset(\Configuration::$values['PS_HIGHT_DPI']);
        ImageFormatConfiguration::$formats = ['jpg'];
    }

    public function testGenerate_OneFormat_WritesOneThumbnailPerTypeNextToTheSource(): void
    {
        (new ThumbnailGenerator())->generate(self::SOURCE, [self::type('small_default', 98, 98), self::type('home_default', 250, 250)], 12);

        self::assertSame([
            ['target' => '/img/p/1/2/12-small_default.jpg', 'width' => 98, 'height' => 98, 'format' => 'jpg', 'force' => false],
            ['target' => '/img/p/1/2/12-home_default.jpg', 'width' => 250, 'height' => 250, 'format' => 'jpg', 'force' => false],
        ], \ImageManager::$resized);
    }

    public function testGenerate_SeveralFormats_ForcesAllButJpg(): void
    {
        ImageFormatConfiguration::$formats = ['jpg', 'webp', 'avif'];

        (new ThumbnailGenerator())->generate(self::SOURCE, [self::type('cart_default', 125, 125)], 12);

        self::assertSame(
            [['12-cart_default.jpg', false], ['12-cart_default.webp', true], ['12-cart_default.avif', true]],
            array_map(static fn (array $call): array => [basename($call['target']), $call['force']], \ImageManager::$resized)
        );
    }

    public function testGenerate_HighDpi_AddsA2xThumbnailAtTwiceTheSize(): void
    {
        \Configuration::$values['PS_HIGHT_DPI'] = 1;

        (new ThumbnailGenerator())->generate(self::SOURCE, [self::type('large_default', 800, 600)], 12);

        self::assertSame(
            [['12-large_default.jpg', 800, 600], ['12-large_default2x.jpg', 1600, 1200]],
            array_map(static fn (array $call): array => [basename($call['target']), $call['width'], $call['height']], \ImageManager::$resized)
        );
    }

    public function testGenerate_EscapedTypeName_IsUnescapedInThePath(): void
    {
        (new ThumbnailGenerator())->generate(self::SOURCE, [self::type("it\\'s", 10, 10)], 12);

        self::assertSame("12-it's.jpg", basename(\ImageManager::$resized[0]['target']));
    }

    public function testGenerate_ResizeFails_ThrowsWithTheTypeName(): void
    {
        \ImageManager::$result = false;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"small_default"');

        (new ThumbnailGenerator())->generate(self::SOURCE, [self::type('small_default', 98, 98)], 12);
    }

    private static function type(string $name, int $width, int $height): \ImageType
    {
        $type = new \ImageType();
        $type->name = $name;
        $type->width = $width;
        $type->height = $height;

        return $type;
    }
}
