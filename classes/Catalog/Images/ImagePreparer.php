<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

use ImageManager;
use ImageType;

/**
 * Turns a photo as it comes (phone, camera, packshot) into the original a product image
 * needs: upright, no larger than the largest product image of the theme, no metadata,
 * compressed with the quality of the shop. Every thumbnail is cut from this original:
 * a 6000 px photo would cost each of them, and the disk, for nothing.
 */
class ImagePreparer
{
    public const MAX_PIXELS = 50_000_000;
    private const ACCEPTED_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF];
    private const DEFAULT_MAX_SIDE = 2000;
    private const MIN_MAX_SIDE = 800;
    // Back office cards.
    private const PREVIEW_SIDE = 384;
    // What the agent looks at: a picture costs it tokens by its area.
    public const AGENT_SIDE = 256;
    private const PREVIEW_QUALITY = 70;

    /**
     * Longest side of the largest product image type: no thumbnail needs more.
     */
    public function maxSide(): int
    {
        $largest = 0;
        foreach (ImageType::getImagesTypes('products') ?: [] as $type) {
            $largest = max($largest, (int) $type['width'], (int) $type['height']);
        }

        return $largest > 0 ? max($largest, self::MIN_MAX_SIDE) : self::DEFAULT_MAX_SIDE;
    }

    /**
     * Writes the prepared original to $target.
     *
     * @return array{width: int, height: int, fingerprint: ImageFingerprint}
     *
     * @throws \InvalidArgumentException when the file is not a usable picture
     * @throws \RuntimeException when it cannot be written
     */
    public function prepare(string $source, string $target): array
    {
        $info = self::quietly(static fn () => getimagesize($source));
        if (false === $info || !in_array($info[2], self::ACCEPTED_TYPES, true)) {
            throw new PhotoRejected('Only JPG, PNG, WebP and GIF pictures are accepted.');
        }
        [$width, $height] = $info;
        if ($width * $height > self::MAX_PIXELS) {
            throw new PhotoRejected('The picture is %width% × %height% pixels: at most %max% megapixels.', ['%width%' => $width, '%height%' => $height, '%max%' => self::MAX_PIXELS / 1_000_000]);
        }
        if (!ImageManager::checkImageMemoryLimit($source) || !self::fitsInMemory($width, $height)) {
            throw new PhotoRejected('The picture is too large for the memory of the server.');
        }

        // ImageManager::resize() turns the picture upright from its EXIF orientation
        // (quarter turns: 6 and 8): the target size is the size once turned.
        if (in_array($this->orientation($source), [6, 8], true)) {
            [$width, $height] = [$height, $width];
        }
        $maxSide = $this->maxSide();
        $scale = min(1, $maxSide / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        // Same call as the core for an original: JPEG at the shop's quality, metadata dropped.
        if (!ImageManager::resize($source, $target, $targetWidth, $targetHeight)) {
            throw new \RuntimeException('The picture could not be converted.');
        }

        $image = $this->load($target);
        $fingerprint = ImageFingerprint::fromGdImage($image);
        $result = ['width' => imagesx($image), 'height' => imagesy($image), 'fingerprint' => $fingerprint];

        return $result;
    }

    /**
     * Fingerprint of a picture already on the shop.
     *
     * @throws \InvalidArgumentException when it cannot be read
     */
    /**
     * GD holds 4 bytes per pixel for a true-colour picture, plus the resized copy: the core check
     * assumes 1 channel for PNG and underestimates it, so a big PNG could end the request with a fatal error.
     */
    private static function fitsInMemory(int $width, int $height): bool
    {
        $limit = \Tools::getMemoryLimit();
        if ($limit <= 0) {
            return true;
        }

        return memory_get_usage() + $width * $height * 5 * 1.7 < $limit;
    }

    public function fingerprint(string $file): ImageFingerprint
    {
        if (!ImageManager::checkImageMemoryLimit($file)) {
            throw new \InvalidArgumentException('The picture is too large for the memory of the server.');
        }
        $image = $this->load($file);
        $fingerprint = ImageFingerprint::fromGdImage($image);

        return $fingerprint;
    }

    /**
     * Small JPEG of the picture, what the back office shows.
     *
     * @throws \InvalidArgumentException|\RuntimeException
     */
    public function writePreview(string $source, string $target): void
    {
        if (!imagejpeg($this->scaled($this->load($source), self::PREVIEW_SIDE), $target, self::PREVIEW_QUALITY)) {
            throw new \RuntimeException('The preview could not be written.');
        }
    }

    /**
     * Smaller JPEG of the picture, for the agent.
     *
     * @throws \InvalidArgumentException|\RuntimeException
     */
    public function thumbnail(string $source): string
    {
        // Decoded before the buffer opens: a damaged file must not leave it open.
        $scaled = $this->scaled($this->load($source), self::AGENT_SIDE);
        ob_start();
        try {
            $written = imagejpeg($scaled, null, self::PREVIEW_QUALITY);
        } finally {
            $jpeg = (string) ob_get_clean();
        }
        if (!$written) {
            throw new \RuntimeException('The preview could not be made.');
        }

        return $jpeg;
    }

    private function scaled(\GdImage $image, int $side): \GdImage
    {
        $scale = min(1, $side / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $scaled = imagecreatetruecolor($width, $height);
        imagefill($scaled, 0, 0, (int) imagecolorallocate($scaled, 255, 255, 255));
        imagecopyresampled($scaled, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $scaled;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function load(string $file): \GdImage
    {
        $content = self::quietly(static fn () => file_get_contents($file));
        $image = false === $content ? false : self::quietly(static fn () => imagecreatefromstring($content));
        if (!$image instanceof \GdImage) {
            throw new PhotoRejected('The picture cannot be read.');
        }

        return $image;
    }

    private function orientation(string $file): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $exif = self::quietly(static fn () => exif_read_data($file));

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    /**
     * Runs a GD or EXIF call whose warnings on a damaged file are already answered by
     * its false return value.
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private static function quietly(callable $call): mixed
    {
        set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE);
        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
