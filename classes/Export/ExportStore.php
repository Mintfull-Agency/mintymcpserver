<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

/**
 * Zip archives kept for a short time, to be downloaded through the export front controller.
 *
 * The folder sits in upload/ (shared between the web servers of a shop, like the dropped photos)
 * but is never served directly: the public id of an archive is a 128-bit random value, and the
 * files are named after its SHA-256, so knowing a download link gives no path to the file. The
 * folder also refuses listing and direct access (index.php, .htaccess). Expired archives are
 * deleted on the next export.
 */
class ExportStore
{
    public const LIFETIME_SECONDS = 3600;
    private const FOLDER = 'mintymcpserver-exports/';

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
     * Writes the bundle and manifest.json as one zip archive.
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
            throw new \RuntimeException('The export archive cannot be created in ' . $directory . '.');
        }
        foreach ($bundle->files() as $path => $contents) {
            $zip->addFromString($path, $contents);
            // PDF and zip files are already compressed.
            if (preg_match('/\.(pdf|zip|png|jpe?g|webp|gif)$/i', $path)) {
                $zip->setCompressionName($path, \ZipArchive::CM_STORE);
            }
        }
        $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        if (!$zip->close() || !rename($temporary, $base . '.zip')) {
            self::unlink($temporary);
            throw new \RuntimeException('The export archive could not be written in ' . $directory . '.');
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
        if (false === file_put_contents($base . '.json', (string) json_encode($meta), LOCK_EX)) {
            self::unlink($base . '.zip');
            throw new \RuntimeException('The export archive could not be registered in ' . $directory . '.');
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
     * Deletes the expired archives, and leftovers of an interrupted write older than the lifetime.
     *
     * @return int number of archives deleted
     */
    public function purgeExpired(): int
    {
        if (!is_dir($this->directory)) {
            return 0;
        }
        $now = ($this->now)();
        $deleted = 0;
        foreach (scandir($this->directory) ?: [] as $entry) {
            $file = $this->directory . $entry;
            if (str_ends_with($entry, '.json')) {
                $meta = json_decode((string) file_get_contents($file), true);
                $expiresAt = is_array($meta) && isset($meta['expires_at']) ? strtotime((string) $meta['expires_at']) : false;
                if (false === $expiresAt || $expiresAt <= $now->getTimestamp()) {
                    $base = substr($file, 0, -5);
                    self::unlink($base . '.zip');
                    self::unlink($file);
                    ++$deleted;
                }
            } elseif ((str_ends_with($entry, '.tmp') || str_ends_with($entry, '.zip'))
                && is_file($file)
                && !is_file(preg_replace('/\.(tmp|zip)$/', '.json', $file) ?? '')
                && (int) filemtime($file) < $now->getTimestamp() - self::LIFETIME_SECONDS) {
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

    private static function fileKey(string $id): string
    {
        return hash('sha256', 'mintymcpserver-export:' . $id);
    }

    private function ensureDirectory(): string
    {
        $directory = $this->directory;
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('The export folder ' . $directory . ' cannot be created.');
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
