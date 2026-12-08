<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

/**
 * Files gathered in memory before they are written as one zip archive.
 *
 * Paths are relative to the root of the archive and made safe here: no absolute path, no "..",
 * no control characters. The limits keep one tool call within the memory and the time of a
 * PHP request.
 *
 * @internal
 */
final class ExportBundle
{
    public const MAX_FILE_BYTES = 64 * 1024 * 1024;
    public const MAX_TOTAL_BYTES = 256 * 1024 * 1024;
    public const MAX_FILES = 1000;

    /** @var array<string, string> path => contents */
    private array $files = [];

    private int $bytes = 0;

    /**
     * Adds a file; a name already used gets a numbered suffix ("invoice-2.pdf").
     *
     * @return string the path the file got in the archive
     *
     * @throws ExportLimitReached
     */
    public function add(string $path, string $contents): string
    {
        $path = self::safePath($path);
        $size = strlen($contents);
        if ($size > self::MAX_FILE_BYTES) {
            throw new ExportLimitReached(sprintf('"%s" weighs %d MB, more than the %d MB allowed for one file.', $path, (int) ceil($size / 1048576), self::MAX_FILE_BYTES / 1048576));
        }
        if (count($this->files) >= self::MAX_FILES) {
            throw new ExportLimitReached(sprintf('The archive already holds %d files.', self::MAX_FILES));
        }
        if ($this->bytes + $size > self::MAX_TOTAL_BYTES) {
            throw new ExportLimitReached(sprintf('The archive would exceed %d MB.', self::MAX_TOTAL_BYTES / 1048576));
        }

        $path = $this->unique($path);
        $this->files[$path] = $contents;
        $this->bytes += $size;

        return $path;
    }

    /**
     * @return array<string, string> path => contents
     */
    public function files(): array
    {
        return $this->files;
    }

    public function isEmpty(): bool
    {
        return [] === $this->files;
    }

    public function bytes(): int
    {
        return $this->bytes;
    }

    /**
     * One path segment usable as a folder or file name on any system.
     */
    public static function safeName(string $name, string $fallback = 'file'): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|#%]+/u', '-', $name) ?? '';
        $name = preg_replace('/-{2,}/', '-', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '', " .-");
        $name = mb_substr($name, 0, 120);

        return '' === $name ? $fallback : $name;
    }

    private static function safePath(string $path): string
    {
        $segments = [];
        foreach (preg_split('#[/\\\\]+#', $path) ?: [] as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                continue;
            }
            $segments[] = self::safeName($segment);
        }

        return [] === $segments ? 'file' : implode('/', $segments);
    }

    private function unique(string $path): string
    {
        if (!isset($this->files[$path])) {
            return $path;
        }
        $dot = strrpos($path, '.');
        $slash = strrpos($path, '/');
        $hasExtension = false !== $dot && (false === $slash || $dot > $slash);
        $base = $hasExtension ? substr($path, 0, $dot) : $path;
        $extension = $hasExtension ? substr($path, $dot) : '';
        for ($i = 2; isset($this->files[$base . '-' . $i . $extension]); ++$i) {
        }

        return $base . '-' . $i . $extension;
    }
}
