<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog\Images;

use Mintfull\MintyMcpServer\Catalog\Images\ImageFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImageFingerprintTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('GD is needed to draw the pictures.');
        }
    }

    public function testIsSameImageAs_SamePhotoResizedAndCompressed_Matches(): void
    {
        $photo = $this->packshot(800, 600, [200, 30, 60]);
        $copy = $this->recompress($this->resize($photo, 320, 240), 40);

        self::assertTrue(ImageFingerprint::fromGdImage($photo)->isSameImageAs(ImageFingerprint::fromGdImage($copy)));
    }

    public function testIsSameImageAs_SameShotInAnotherShade_DoesNotMatch(): void
    {
        $red = ImageFingerprint::fromGdImage($this->packshot(800, 600, [200, 30, 60]));
        $nude = ImageFingerprint::fromGdImage($this->packshot(800, 600, [225, 180, 160]));

        self::assertFalse($red->isSameImageAs($nude));
    }

    /**
     * @return iterable<string, array{array{int, int, int}, array{int, int, int}}>
     */
    public static function shades(): iterable
    {
        $red = [200, 20, 40];
        $pink = [240, 120, 160];
        $carmine = [150, 0, 24];
        $navy = [20, 30, 90];
        $black = [10, 10, 10];

        yield 'red and pink' => [$red, $pink];
        yield 'red and carmine' => [$red, $carmine];
        yield 'pink and carmine' => [$pink, $carmine];
        yield 'red and navy' => [$red, $navy];
        yield 'carmine and navy' => [$carmine, $navy];
        yield 'navy and black' => [$navy, $black];
    }

    /**
     * The coloured part is small on a white background: averaged with it, the shades used to look alike.
     *
     * @param array{int, int, int} $first
     * @param array{int, int, int} $second
     */
    #[DataProvider('shades')]
    public function testIsSameImageAs_SameLipstickShotInAnotherShade_DoesNotMatch(array $first, array $second): void
    {
        $a = ImageFingerprint::fromGdImage($this->lipstick(600, 800, $first));
        $b = ImageFingerprint::fromGdImage($this->lipstick(600, 800, $second));

        self::assertSame(0, $a->shapeDistance($b), 'same shot, only the shade differs');
        self::assertFalse($a->isSameImageAs($b));
        self::assertFalse($b->isSameImageAs($a));
    }

    /**
     * @return iterable<string, array{array{int, int, int}, int, int, int}>
     */
    public static function copies(): iterable
    {
        foreach (['red' => [200, 20, 40], 'pink' => [240, 120, 160], 'carmine' => [150, 0, 24], 'navy' => [20, 30, 90]] as $name => $rgb) {
            yield $name . ' recompressed' => [$rgb, 600, 800, 40];
            yield $name . ' halved' => [$rgb, 300, 400, 85];
            yield $name . ' doubled' => [$rgb, 1200, 1600, 90];
            yield $name . ' thumbnail' => [$rgb, 150, 200, 60];
        }
    }

    /**
     * @param array{int, int, int} $rgb
     */
    #[DataProvider('copies')]
    public function testIsSameImageAs_SameLipstickResizedOrRecompressed_Matches(array $rgb, int $width, int $height, int $quality): void
    {
        $photo = $this->lipstick(600, 800, $rgb);
        $copy = $this->recompress($this->resize($photo, $width, $height), $quality);

        self::assertTrue(ImageFingerprint::fromGdImage($photo)->isSameImageAs(ImageFingerprint::fromGdImage($copy)));
    }

    public function testToString_Length_FitsTheColumn(): void
    {
        self::assertSame(ImageFingerprint::LENGTH, strlen(ImageFingerprint::fromGdImage($this->lipstick(300, 400, [200, 20, 40]))->toString()));
    }

    public function testIsSameImageAs_AnotherComposition_DoesNotMatch(): void
    {
        $front = ImageFingerprint::fromGdImage($this->packshot(800, 600, [200, 30, 60]));
        $side = ImageFingerprint::fromGdImage($this->packshot(800, 600, [200, 30, 60], true));

        self::assertFalse($front->isSameImageAs($side));
    }

    public function testFromString_ToString_RoundTrips(): void
    {
        $fingerprint = ImageFingerprint::fromGdImage($this->packshot(400, 400, [10, 120, 200]));

        self::assertSame($fingerprint->toString(), ImageFingerprint::fromString($fingerprint->toString())->toString());
        self::assertSame(0, $fingerprint->shapeDistance(ImageFingerprint::fromString($fingerprint->toString())));
    }

    /**
     * @dataProvider invalidStrings
     */
    public function testFromString_NotAFingerprint_Throws(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ImageFingerprint::fromString($value);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidStrings(): array
    {
        return [
            'empty' => [''],
            'shape only' => [str_repeat('a', 16)],
            'not hexadecimal' => [str_repeat('z', 16) . ':ffffff:' . str_repeat('0', 128)],
            'former format' => [str_repeat('a', 16) . ':' . str_repeat('0', 96)],
        ];
    }

    /**
     * A product on a white background: a tall bottle, and a cap off to one side.
     *
     * @param array{int, int, int} $rgb
     */
    private function packshot(int $width, int $height, array $rgb, bool $mirrored = false): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        $color = (int) imagecolorallocate($image, ...$rgb);
        $bottle = [(int) ($width * 0.4), (int) ($height * 0.15), (int) ($width * 0.55), (int) ($height * 0.9)];
        $cap = [(int) ($width * 0.62), (int) ($height * 0.6), (int) ($width * 0.75), (int) ($height * 0.9)];
        if ($mirrored) {
            $bottle = [$width - $bottle[2], $bottle[1], $width - $bottle[0], $bottle[3]];
            $cap = [$width - $cap[2], (int) ($height * 0.1), $width - $cap[0], (int) ($height * 0.4)];
        }
        imagefilledrectangle($image, ...[...$bottle, $color]);
        imagefilledellipse($image, (int) (($cap[0] + $cap[2]) / 2), (int) (($cap[1] + $cap[3]) / 2), $cap[2] - $cap[0], $cap[3] - $cap[1], (int) imagecolorallocate($image, 40, 40, 40));

        return $image;
    }

    /**
     * A lipstick on a white background: dark body, coloured bullet, soft shadow.
     *
     * @param array{int, int, int} $rgb
     */
    private function lipstick(int $width, int $height, array $rgb): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, (int) ($width * 0.40), (int) ($height * 0.35), (int) ($width * 0.60), (int) ($height * 0.85), (int) imagecolorallocate($image, 40, 40, 40));
        imagefilledrectangle($image, (int) ($width * 0.42), (int) ($height * 0.15), (int) ($width * 0.58), (int) ($height * 0.35), (int) imagecolorallocate($image, ...$rgb));
        for ($i = 0; $i < 20; ++$i) {
            // Narrow images run out of shadow before the loop ends: PHP 8.6 rejects a negative width.
            $shadowWidth = (int) ($width * 0.3) - $i * 5;
            if ($shadowWidth <= 0) {
                break;
            }
            imagefilledellipse($image, (int) ($width * 0.5), (int) ($height * 0.87), $shadowWidth, 20 - $i, (int) imagecolorallocate($image, 230 + $i, 230 + $i, 230 + $i));
        }

        return $image;
    }

    private function resize(\GdImage $image, int $width, int $height): \GdImage
    {
        $target = imagecreatetruecolor($width, $height);
        imagecopyresampled($target, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $target;
    }

    private function recompress(\GdImage $image, int $quality): \GdImage
    {
        ob_start();
        imagejpeg($image, null, $quality);
        $jpeg = imagecreatefromstring((string) ob_get_clean());
        self::assertInstanceOf(\GdImage::class, $jpeg);

        return $jpeg;
    }
}
