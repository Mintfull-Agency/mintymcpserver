<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

use Mintfull\MintyMcpServer\Support\Json;

/**
 * A JSON file of the PrestaShop cache directory, cleared with the cache (Advanced Parameters >
 * Performance). Written atomically, and never with a PHP warning: in debug mode a warning would
 * be printed into the MCP response.
 *
 * @internal
 */
final class CacheFile
{
    public function __construct(private readonly ?string $path)
    {
    }

    /**
     * $relative is a path under _PS_CACHE_DIR_; outside PrestaShop nothing is stored.
     */
    public static function inCacheDir(string $relative): self
    {
        return new self(defined('_PS_CACHE_DIR_') ? rtrim((string) constant('_PS_CACHE_DIR_'), '/') . '/' . $relative : null);
    }

    public function directory(): string
    {
        return null === $this->path ? '' : dirname($this->path);
    }

    /**
     * @return array<mixed> [] when the file is missing or unreadable
     */
    public function read(): array
    {
        if (null === $this->path || !is_file($this->path) || !is_readable($this->path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->path), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<mixed> $data
     *
     * @return bool false when it could not be written (outside PrestaShop included)
     */
    public function write(array $data): bool
    {
        if (null === $this->path) {
            return false;
        }
        try {
            // Invalid UTF-8 (a module name...) is replaced, never turned into an empty file.
            $json = Json::encode($data);
        } catch (\JsonException) {
            return false;
        }
        $directory = dirname($this->path);
        $writable = is_dir($directory) ? is_writable($directory) : is_writable(dirname($directory)) && self::makeDirectory($directory);
        if (!$writable) {
            return false;
        }
        $temporary = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (strlen($json) === file_put_contents($temporary, $json) && rename($temporary, $this->path)) {
            return true;
        }
        if (is_file($temporary)) {
            unlink($temporary);
        }

        return false;
    }

    /**
     * Two requests may create the directory at the same time: the one that loses gets a warning
     * from mkdir(), which must not reach the response.
     */
    private static function makeDirectory(string $directory): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            mkdir($directory, 0775);
        } finally {
            restore_error_handler();
        }

        return is_dir($directory) && is_writable($directory);
    }
}
