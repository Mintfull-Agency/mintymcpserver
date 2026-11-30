<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

use Mintfull\MintyMcpServer\Exception\ToolException;

/**
 * The text files at the root of the PrestaShop installation that crawlers read (robots.txt,
 * llms.txt). One file for the whole installation: every shop of a multistore shares it.
 */
class RootFiles
{
    public const ROBOTS = 'robots.txt';
    public const LLMS = 'llms.txt';

    /** What Google reads of a robots.txt; also the cap for llms.txt. */
    public const MAX_BYTES = 512000;

    private const NAMES = [self::ROBOTS, self::LLMS];

    public function __construct(private readonly string $root)
    {
    }

    /**
     * The file as it is, its first MAX_BYTES, byte order mark dropped; null when absent or unreadable.
     *
     * @return array{content: string, size: int, last_modified: string, truncated: bool}|null
     */
    public function read(string $name): ?array
    {
        $path = $this->path($name);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $handle = fopen($path, 'rb');
        if (false === $handle) {
            return null;
        }
        $content = (string) fread($handle, self::MAX_BYTES);
        fclose($handle);
        $size = (int) filesize($path);
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        return [
            'content' => $content,
            'size' => $size,
            'last_modified' => date(DATE_ATOM, (int) filemtime($path)),
            'truncated' => $size > self::MAX_BYTES,
        ];
    }

    public function isWritable(string $name): bool
    {
        $path = $this->path($name);

        return is_file($path) ? is_writable($path) : is_writable($this->root);
    }

    /**
     * Replaces the file whole. Atomically when the root can be written (a temporary file next to
     * it, then renamed, so a crawler never reads half a file), keeping the rights of the old file.
     * A symbolic link (a file kept on a shared volume) is written through, so that it stays a link;
     * so is a file the web server may write in a root it may not.
     *
     * @throws ToolException when the file cannot be written
     */
    public function write(string $name, string $content): void
    {
        $path = $this->path($name);
        if (!$this->isWritable($name)) {
            throw new ToolException(
                sprintf('%s cannot be written: the web server has no write access to it or to the shop root.', $name),
                'Ask the host to give the web server write access to the PrestaShop root, or upload the proposed content by hand.'
            );
        }
        if (is_link($path) || !is_writable($this->root)) {
            if (false === file_put_contents($path, $content, LOCK_EX)) {
                throw new ToolException(sprintf('%s could not be written.', $name), 'Check the free space and the rights of the PrestaShop root.');
            }

            return;
        }
        $mode = is_file($path) ? fileperms($path) & 0777 : 0644;
        $temp = tempnam($this->root, '.mintymcpserver-');
        // tempnam() falls back to the system temporary folder: a rename from there is a copy, not atomic.
        if (false === $temp || realpath(dirname($temp)) !== realpath($this->root)) {
            if (is_string($temp) && is_file($temp)) {
                unlink($temp);
            }
            throw new ToolException(sprintf('%s cannot be written: no temporary file in the shop root.', $name), 'Check the free space and the rights of the PrestaShop root.');
        }
        if (false === file_put_contents($temp, $content) || !chmod($temp, $mode) || !rename($temp, $path)) {
            if (is_file($temp)) {
                unlink($temp);
            }
            throw new ToolException(sprintf('%s could not be written.', $name), 'Check the free space and the rights of the PrestaShop root.');
        }
    }

    public function path(string $name): string
    {
        if (!in_array($name, self::NAMES, true)) {
            throw new \InvalidArgumentException('Unsupported root file ' . $name);
        }

        return rtrim($this->root, '/') . '/' . $name;
    }
}
