<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\PrettyBlocks\MediaImporter;
use Mintfull\MintyMcpServer\PrettyBlocks\MediaTypes;
use PrestaShop\PrestaShop\Adapter\ServiceLocator;
use PrestaShop\PrestaShop\Core\Image\ImageFormatConfiguration;

/**
 * A brand or supplier logo, or a colour texture, taken from a public https URL. The download goes
 * through MediaImporter (its SSRF guard: public addresses only, pinned DNS, size and time limits)
 * into img/tmp, then the image is written as the back office upload writes it.
 */
class RemoteImage
{
    private const TMP_PATH = '$/img/tmp/';

    public function __construct(private readonly MediaImporter $importer)
    {
    }

    /**
     * Refuses anything but an absolute https URL, before any write.
     */
    public static function assertHttpsUrl(string $url, string $field): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || 'https' !== strtolower((string) ($parts['scheme'] ?? '')) || '' === (string) ($parts['host'] ?? '')) {
            throw new InvalidArgumentsException(
                sprintf('%s must be an absolute https URL of a JPG, PNG, GIF or WebP image.', $field),
                'Give the public https address of the image, or leave it out and add the image in the back office.',
                [$field => 'https URL expected']
            );
        }
    }

    /**
     * Writes the image as {directory}{id}.jpg, and the thumbnails of the image types of $scope
     * ("manufacturers", "suppliers"), or none when $scope is null. $miniCache is the back office
     * preview kept in img/tmp, dropped so that the new image shows there.
     */
    public function store(string $url, int $idShop, string $directory, int $id, ?string $scope, ?string $miniCache = null): void
    {
        self::assertHttpsUrl($url, 'image_url');
        $this->importer->startBatch();
        try {
            $stored = $this->importer->import($url, ['path' => self::TMP_PATH], $idShop);
            if ($stored === $url) {
                throw new InvalidArgumentsException(
                    'The image is already on this shop: give the address of the original image on another site, or add it in the back office.',
                    'Upload the image from the back office page of the object.'
                );
            }
            $file = rtrim(_PS_ROOT_DIR_, '/') . '/img/tmp/' . basename((string) parse_url($stored, PHP_URL_PATH));
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (!is_file($file) || 'image' !== MediaTypes::of($extension) || !\ImageManager::isRealImage($file)) {
                throw new InvalidArgumentsException('The URL is not a JPG, PNG, GIF or WebP image.', 'Give the URL of an image file.');
            }
            if (!\ImageManager::checkImageMemoryLimit($file)) {
                throw new InvalidArgumentsException('The image is too large for the memory of the shop.', 'Give a smaller image.');
            }
            if (!\ImageManager::resize($file, $directory . $id . '.jpg')) {
                throw new ToolException('The image could not be written on the shop.', 'Check that the image folder is writable, or add the image in the back office.');
            }
            if (null !== $miniCache && is_file(_PS_TMP_IMG_DIR_ . $miniCache)) {
                unlink(_PS_TMP_IMG_DIR_ . $miniCache);
            }
            if (null !== $scope) {
                $this->thumbnails($directory, $id, $scope);
            }
        } finally {
            // The copy in img/tmp is only a step: the files this call downloaded go.
            $this->importer->discardBatch();
        }
    }

    private function thumbnails(string $directory, int $id, string $scope): void
    {
        try {
            $formats = ServiceLocator::get(ImageFormatConfiguration::class)->getGenerationFormats();
        } catch (\Throwable) {
            $formats = ['jpg'];
        }
        $done = true;
        foreach (\ImageType::getImagesTypes($scope) as $type) {
            foreach ($formats as $format) {
                $error = 0;
                $done = \ImageManager::resize(
                    $directory . $id . '.jpg',
                    $directory . $id . '-' . stripslashes((string) $type['name']) . '.' . $format,
                    (int) $type['width'],
                    (int) $type['height'],
                    $format,
                    false,
                    $error
                ) && $done;
            }
        }
        if (!$done) {
            throw new ToolException(
                'The image was saved, but some of its sizes could not be generated.',
                'Regenerate the thumbnails in Design > Image settings.'
            );
        }
    }
}
