<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

/**
 * Zip archives kept for a short time, to be downloaded through the export front controller.
 *
 * The folder sits in upload/ (shared between the web servers of a shop, like the dropped photos)
 * but is never served directly: the public id of an archive is a 128-bit random value, and the
 * files are named after its SHA-256, so knowing a download link gives no path to the file. The
 * folder also refuses listing and direct access (index.php, .htaccess). Expired archives, and
 * the leftovers of an export interrupted by a fatal error, are deleted on the next export and by
 * the retention purge of the MCP endpoint (McpHttpHandler).
 *
 * Several web servers may share the folder: the metadata of an archive is written to a temporary
 * file then renamed (atomic), and the purge only deletes unreadable metadata once it is older
 * than the lifetime of an archive, so an archive being saved elsewhere is never taken for a
 * broken one.
 */
class ExportStore
{
    public const LIFETIME_SECONDS = 3600;
    private const FOLDER = 'mintymcpserver-exports/';
    private const STAGING_PREFIX = 'staging-';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now
     */
    public function __construct(
        private readonly string $directory,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    public static function createDefault(): self
    {
        return new self(self::defaultDirectory());
    }

    public static function defaultDirectory(): string
    {
        return _PS_UPLOAD_DIR_ . self::FOLDER;
    }

    /**
     * An empty bundle whose files are staged in a folder of its own, inside the export folder.
     *
     * @throws \RuntimeException
     */
    public function newBundle(): ExportBundle
    {
        return new ExportBundle($this->ensureDirectory() . self::STAGING_PREFIX . bin2hex(random_bytes(16)) . '/');
    }

    /**
     * Writes the bundle and manifest.json as one zip archive. The bundle is left as is: discard it.
     *
     * @param array<string, mixed> $manifest
     *
     * @throws \RuntimeException
     */
    public function save(ExportBundle $bundle, array $manifest, int $idShop, int $idToken, string $fileName): StoredExport
    {
        $this->purgeExpired();
        $directory = $this->ensureDirectory();

        $id = bin2hex(random_bytes(16));
        $base = $directory . self::fileKey($id);
        $temporary = $base . '.tmp';

        $zip = new \ZipArchive();
        if (true !== $zip->open($temporary, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
            throw new \RuntimeException('The export archive cannot be created in ' . $this->shownDirectory() . '.');
        }
        foreach ($bundle->files() as $path => $staged) {
            // Read from disk when the archive is closed: the contents never sit in memory.
            $zip->addFile($staged, $path);
            // PDF and zip files are already compressed.
            if (preg_match('/\.(pdf|zip|png|jpe?g|webp|gif)$/i', $path)) {
                $zip->setCompressionName($path, \ZipArchive::CM_STORE);
            }
        }
        $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (!$zip->close() || !rename($temporary, $base . '.zip')) {
            self::unlink($temporary);
            throw new \RuntimeException('The export archive could not be written in ' . $this->shownDirectory() . '.');
        }

        $export = new StoredExport(
            $id,
            $idShop,
            $idToken,
            ExportBundle::safeName($fileName, 'export') . '.zip',
            (int) filesize($base . '.zip'),
            ($this->now)()->modify('+' . self::LIFETIME_SECONDS . ' seconds')
        );
        $meta = [
            'id_shop' => $export->idShop,
            'id_token' => $export->idToken,
            'file_name' => $export->fileName,
            'size' => $export->size,
            'expires_at' => $export->expiresAt->format(\DateTimeInterface::ATOM),
        ];
        // Written aside then renamed: a reader never sees a half-written file.
        $metaTemporary = $base . '.meta.tmp';
        if (false === file_put_contents($metaTemporary, (string) json_encode($meta)) || !rename($metaTemporary, $base . '.json')) {
            self::unlink($metaTemporary);
            self::unlink($base . '.zip');
            throw new \RuntimeException('The export archive could not be registered in ' . $this->shownDirectory() . '.');
        }

        return $export;
    }

    /**
     * The archive behind a download id, expired or not; null for an unknown or malformed id.
     */
    public function find(string $id): ?StoredExport
    {
        if (1 !== preg_match('/^[a-f0-9]{32}$/', $id)) {
            return null;
        }
        $base = $this->directory . self::fileKey($id);
        if (!is_file($base . '.json') || !is_file($base . '.zip')) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($base . '.json'), true);
        if (!is_array($meta) || !isset($meta['id_shop'], $meta['id_token'], $meta['file_name'], $meta['expires_at'])) {
            return null;
        }
        try {
            $expiresAt = new \DateTimeImmutable((string) $meta['expires_at']);
        } catch (\Exception) {
            return null;
        }

        return new StoredExport($id, (int) $meta['id_shop'], (int) $meta['id_token'], (string) $meta['file_name'], (int) filesize($base . '.zip'), $expiresAt);
    }

    public function path(StoredExport $export): string
    {
        return $this->directory . self::fileKey($export->id) . '.zip';
    }

    /**
     * Deletes the expired archives, and the leftovers of an interrupted export (archive without
     * metadata, unreadable metadata, staging folder) once they are older than the lifetime.
     *
     * @return int number of archives deleted
     */
    public function purgeExpired(): int
    {
        if (!is_dir($this->directory)) {
            return 0;
        }
        $now = ($this->now)()->getTimestamp();
        $staleBefore = $now - self::LIFETIME_SECONDS;
        $deleted = 0;
        foreach (scandir($this->directory) ?: [] as $entry) {
            $file = $this->directory . $entry;
            if (str_starts_with($entry, self::STAGING_PREFIX)) {
                if (is_dir($file) && self::modifiedAt($file) < $staleBefore) {
                    ExportBundle::removeFolder($file);
                }
            } elseif (str_ends_with($entry, '.json')) {
                $meta = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                $expiresAt = is_array($meta) && isset($meta['expires_at']) ? strtotime((string) $meta['expires_at']) : false;
                $expired = false === $expiresAt
                    // Unreadable: only a leftover once older than any archive could live.
                    ? self::modifiedAt($file) < $staleBefore
                    : $expiresAt <= $now;
                if ($expired) {
                    self::unlink(substr($file, 0, -5) . '.zip');
                    self::unlink($file);
                    ++$deleted;
                }
            } elseif ((str_ends_with($entry, '.tmp') || str_ends_with($entry, '.zip'))
                && is_file($file)
                && !is_file(preg_replace('/(\.meta)?\.(tmp|zip)$/', '.json', $file) ?? '')
                && self::modifiedAt($file) < $staleBefore) {
                self::unlink($file);
            }
        }

        return $deleted;
    }

    /**
     * Removes the folder and every archive in it (module uninstall).
     */
    public function removeDirectory(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }
        foreach (scandir($this->directory) ?: [] as $entry) {
            if (is_file($this->directory . $entry)) {
                unlink($this->directory . $entry);
            } elseif (str_starts_with($entry, self::STAGING_PREFIX)) {
                ExportBundle::removeFolder($this->directory . $entry);
            }
        }
        rmdir($this->directory);
    }

    private static function unlink(string $file): void
    {
        if (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * 0 when the file is gone (deleted meanwhile by another server).
     */
    private static function modifiedAt(string $file): int
    {
        clearstatcache(true, $file);

        return file_exists($file) ? (int) filemtime($file) : 0;
    }

    /**
     * The folder as shown in error messages, which may reach the MCP client: no absolute path.
     */
    private function shownDirectory(): string
    {
        return 'the export folder (' . basename(rtrim($this->directory, '/')) . ')';
    }

    private static function fileKey(string $id): string
    {
        return hash('sha256', 'mintymcpserver-export:' . $id);
    }

    private function ensureDirectory(): string
    {
        $directory = $this->directory;
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('The export folder (' . basename(rtrim($directory, '/')) . ') cannot be created.');
        }
        if (!is_file($directory . 'index.php')) {
            file_put_contents($directory . 'index.php', "<?php\nheader('HTTP/1.1 404 Not Found');\nexit;\n");
        }
        if (!is_file($directory . '.htaccess')) {
            file_put_contents($directory . '.htaccess', "Require all denied\n");
        }

        return $directory;
    }
}
