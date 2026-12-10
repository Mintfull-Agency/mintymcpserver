<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

/**
 * Files gathered for one zip archive, written to a staging folder as they are added.
 *
 * Contents never stay in memory: each file goes to disk at once, and the archive is built from
 * those files, so a page of large print files does not reach the PHP memory limit. Paths are
 * relative to the root of the archive and made safe here: no absolute path, no "..", no control
 * characters. The limits keep one archive within the disk and the time of a PHP request.
 *
 * @internal
 */
final class ExportBundle
{
    public const MAX_FILE_BYTES = 64 * 1024 * 1024;
    public const MAX_TOTAL_BYTES = 256 * 1024 * 1024;
    public const MAX_FILES = 1000;

    /** @var array<string, string> path in the archive => staged file */
    private array $files = [];

    private int $bytes = 0;

    private readonly string $stagingDirectory;

    /**
     * @param string $stagingDirectory a folder for this bundle only, created on the first file and
     *                                 deleted by discard()
     */
    public function __construct(string $stagingDirectory)
    {
        $this->stagingDirectory = rtrim($stagingDirectory, '/') . '/';
    }

    /**
     * Adds a file from its contents; a name already used gets a numbered suffix ("invoice-2.pdf").
     *
     * @return string the path the file got in the archive
     *
     * @throws ExportLimitReached
     * @throws \RuntimeException when the staging folder cannot be written
     */
    public function add(string $path, string $contents): string
    {
        $size = strlen($contents);
        $path = $this->checkedPath($path, $size);
        $staged = $this->nextStagedFile();
        if (false === file_put_contents($staged, $contents)) {
            throw new \RuntimeException('A file of the export could not be written in its staging folder.');
        }

        return $this->register($path, $staged, $size);
    }

    /**
     * Adds a file copied from disk, without loading it in memory.
     *
     * @return string the path the file got in the archive
     *
     * @throws ExportLimitReached
     * @throws \RuntimeException when the source cannot be read or the staging folder written
     */
    public function addFromFile(string $path, string $source): string
    {
        $size = is_file($source) && is_readable($source) ? filesize($source) : false;
        if (false === $size) {
            throw new \RuntimeException('The file to add cannot be read.');
        }
        $path = $this->checkedPath($path, $size);
        $staged = $this->nextStagedFile();
        if (!copy($source, $staged)) {
            throw new \RuntimeException('A file of the export could not be copied in its staging folder.');
        }

        return $this->register($path, $staged, $size);
    }

    /**
     * @return array<string, string> path in the archive => staged file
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
     * Deletes the staged files and their folder. The bundle is empty afterwards.
     */
    public function discard(): void
    {
        self::removeFolder($this->stagingDirectory);
        $this->files = [];
        $this->bytes = 0;
    }

    /**
     * Deletes a staging folder (its files are flat).
     */
    public static function removeFolder(string $directory): void
    {
        $directory = rtrim($directory, '/') . '/';
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if (is_file($directory . $entry)) {
                unlink($directory . $entry);
            }
        }
        rmdir($directory);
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

    /**
     * @throws ExportLimitReached
     */
    private function checkedPath(string $path, int $size): string
    {
        $path = self::safePath($path);
        if ($size > self::MAX_FILE_BYTES) {
            throw new ExportLimitReached(sprintf('"%s" weighs %d MB, more than the %d MB allowed for one file.', $path, (int) ceil($size / 1048576), self::MAX_FILE_BYTES / 1048576));
        }
        if (count($this->files) >= self::MAX_FILES) {
            throw new ExportLimitReached(sprintf('The archive already holds %d files.', self::MAX_FILES));
        }
        if ($this->bytes + $size > self::MAX_TOTAL_BYTES) {
            throw new ExportLimitReached(sprintf('The archive would exceed %d MB.', self::MAX_TOTAL_BYTES / 1048576));
        }

        return $this->unique($path);
    }

    private function register(string $path, string $staged, int $size): string
    {
        $this->files[$path] = $staged;
        $this->bytes += $size;

        return $path;
    }

    /**
     * @throws \RuntimeException
     */
    private function nextStagedFile(): string
    {
        $directory = $this->stagingDirectory;
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('The staging folder of the export cannot be created.');
        }

        return $directory . (count($this->files) + 1) . '.part';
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
