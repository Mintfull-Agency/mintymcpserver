<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

/**
 * Media files a block may hold, as PrettyBlocks classifies them.
 */
final class MediaTypes
{
    /** Extension => MIME types accepted when importing. SVG is left out: it can carry scripts. */
    public const IMPORTABLE = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'mp4' => ['video/mp4'],
        'webm' => ['video/webm'],
        'pdf' => ['application/pdf'],
    ];

    private const IMAGES = ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp', 'avif'];
    private const VIDEOS = ['mov', 'mp4', 'webm', 'ogg', 'ogv'];

    public static function of(string $extension): string
    {
        $extension = strtolower($extension);

        return match (true) {
            in_array($extension, self::IMAGES, true) => 'image',
            in_array($extension, self::VIDEOS, true) => 'video',
            default => 'document',
        };
    }

    /**
     * Extension for a detected MIME type, null when it cannot be imported.
     */
    public static function extensionFor(string $mime): ?string
    {
        foreach (self::IMPORTABLE as $extension => $mimes) {
            if ('jpeg' !== $extension && in_array(strtolower($mime), $mimes, true)) {
                return $extension;
            }
        }

        return null;
    }
}
