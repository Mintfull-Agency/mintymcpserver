<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Support\PublicAddressGuard;
use Tools;

/**
 * Copies a public image or video onto the shop, where the block field would have put an
 * upload. The PrettyBlocks editor refuses videos: this is the way to get one in.
 */
class MediaImporter
{
    private const DEFAULT_PATH = '$/modules/prettyblocks/views/images/';
    private const MAX_IMAGE_BYTES = 15 * 1024 * 1024;
    private const MAX_BYTES = 200 * 1024 * 1024;
    private const MAX_REDIRECTS = 3;

    /** Remote files one tool call may import, and their total size. */
    public const MAX_FILES_PER_CALL = 10;
    public const MAX_BYTES_PER_CALL = 300 * 1024 * 1024;

    /** Wall-clock budget of all the downloads of one tool call, in seconds. */
    public const CALL_DEADLINE_SECONDS = 180;

    private ?int $batchDeadline = null;

    private int $batchFiles = 0;
    private int $batchBytes = 0;

    /** @var list<string> files this call created, deleted again by discardBatch() */
    private array $created = [];

    /**
     * Starts the budget of one tool call: MAX_FILES_PER_CALL files, MAX_BYTES_PER_CALL bytes.
     */
    public function startBatch(): void
    {
        $this->batchFiles = 0;
        $this->batchBytes = 0;
        $this->created = [];
        $this->batchDeadline = time() + self::CALL_DEADLINE_SECONDS;
    }

    /**
     * The block holding the imported files was written: they stay.
     */
    public function endBatch(): void
    {
        $this->created = [];
    }

    /**
     * The block write did not happen: deletes the files this call created.
     *
     * @return int number of files deleted
     */
    public function discardBatch(): int
    {
        $deleted = 0;
        foreach ($this->created as $file) {
            if (is_file($file) && unlink($file)) {
                ++$deleted;
            }
        }
        $this->created = [];

        return $deleted;
    }

    /**
     * @param array<string, mixed> $declaration the fileupload field
     *
     * @return string the URL to store
     *
     * @throws InvalidArgumentsException|ToolException|\RuntimeException
     */
    public function import(string $url, array $declaration, int $idShop): string
    {
        $shop = new \Shop($idShop);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (in_array($host, [strtolower((string) $shop->domain), strtolower((string) $shop->domain_ssl)], true)) {
            // Already on the shop: nothing to copy.
            return $url;
        }

        if (++$this->batchFiles > self::MAX_FILES_PER_CALL) {
            throw new InvalidArgumentsException(
                sprintf('At most %d remote files can be imported per call.', self::MAX_FILES_PER_CALL),
                'Split the change into several calls. Nothing was saved.'
            );
        }

        $directory = self::directory(is_string($declaration['path'] ?? null) ? $declaration['path'] : self::DEFAULT_PATH, _PS_ROOT_DIR_);
        $temp = tempnam(sys_get_temp_dir(), 'mintymcpserver');
        if (false === $temp) {
            throw new \RuntimeException('No temporary file available for the download.');
        }

        try {
            $this->download($url, $temp);
            $this->batchBytes += (int) filesize($temp);
            $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($temp);
            $extension = MediaTypes::extensionFor($mime);
            if (null === $extension) {
                throw new InvalidArgumentsException(sprintf('This file is %s: only %s can be imported.', $mime, implode(', ', array_keys(MediaTypes::IMPORTABLE))));
            }
            if ('image' === MediaTypes::of($extension) && (int) filesize($temp) > self::MAX_IMAGE_BYTES) {
                throw new InvalidArgumentsException(sprintf('Images are limited to %d MB.', self::MAX_IMAGE_BYTES / 1024 / 1024));
            }

            $name = Tools::str2url(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME)) ?: 'media';
            $filename = substr($name, 0, 80) . '_' . md5_file($temp) . '.' . $extension;
            $target = $directory . $filename;
            if (!is_file($target)) {
                if (!rename($temp, $target)) {
                    throw new \RuntimeException('The file could not be saved on the shop.');
                }
                $this->created[] = $target;
            }
            chmod($target, 0644);
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }

        return $this->shopBaseUrl($idShop) . ltrim(substr($target, strlen(rtrim(_PS_ROOT_DIR_, '/'))), '/');
    }

    /**
     * Absolute directory of a PrettyBlocks upload path ("$/img/modules/x/", "$" = shop root).
     *
     * @throws InvalidArgumentsException when it leaves the shop or does not exist
     */
    public static function directory(string $path, string $root): string
    {
        if (str_contains($path, '..') || !str_starts_with($path, '$/')) {
            throw new InvalidArgumentsException(sprintf('Unsupported upload path "%s".', $path));
        }
        $directory = rtrim($root, '/') . '/' . trim(substr($path, 2), '/') . '/';
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new InvalidArgumentsException(
                sprintf('The upload folder "%s" is missing or not writable.', $path),
                'Ask the shop administrator to create it or make it writable by the web server.'
            );
        }

        return $directory;
    }

    /**
     * Refuses anything but a public address: the shop must not fetch its own network.
     *
     * @param list<string> $ips addresses the host resolves to
     *
     * @throws InvalidArgumentsException
     */
    public static function assertPublic(string $host, array $ips): void
    {
        PublicAddressGuard::assertPublic($host, $ips, 'Give a public http(s) URL of the file.');
    }

    /**
     * Whether an address is a public unicast one, see PublicAddressGuard::isPublicIp().
     */
    public static function isPublicIp(string $ip): bool
    {
        return PublicAddressGuard::isPublicIp($ip);
    }

    private function download(string $url, string $temp): void
    {
        $limit = min(self::MAX_BYTES, self::MAX_BYTES_PER_CALL - $this->batchBytes);
        if ($limit <= 0) {
            throw new InvalidArgumentsException(
                sprintf('At most %d MB can be imported per call.', intdiv(self::MAX_BYTES_PER_CALL, 1024 * 1024)),
                'Split the change into several calls. Nothing was saved.'
            );
        }
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; ++$redirects) {
            $parts = parse_url($url);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = (string) ($parts['host'] ?? '');
            if (!in_array($scheme, ['http', 'https'], true) || '' === $host) {
                throw new InvalidArgumentsException('An absolute http(s) URL is expected.');
            }
            $ips = $this->resolve($host);
            self::assertPublic($host, $ips);
            $port = (int) ($parts['port'] ?? ('https' === $scheme ? 443 : 80));

            $file = fopen($temp, 'wb');
            if (false === $file) {
                throw new \RuntimeException('No temporary file available for the download.');
            }
            $remaining = null === $this->batchDeadline ? 120 : $this->batchDeadline - time();
            if ($remaining <= 0) {
                throw new InvalidArgumentsException(
                    sprintf('The downloads of this call took more than %d seconds.', self::CALL_DEADLINE_SECONDS),
                    'Send fewer remote media per call, or host them on a faster server. Nothing was saved.'
                );
            }
            $curl = curl_init($url);
            curl_setopt_array($curl, [
                CURLOPT_FILE => $file,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                // Pinned to the address checked above: no second DNS answer.
                CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0])],
                // A proxy taken from the environment would resolve the host itself, past the pin.
                CURLOPT_PROXY => '',
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => max(1, min(120, $remaining)),
                // A server trickling bytes would hold the PHP worker: under 1 KB/s for 20 s, stop.
                CURLOPT_LOW_SPEED_LIMIT => 1024,
                CURLOPT_LOW_SPEED_TIME => 20,
                CURLOPT_MAXFILESIZE => $limit,
                // MAXFILESIZE only trusts Content-Length: also stop a body that runs past it.
                CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => static fn ($curl, int $total, int $downloaded): int => $downloaded > $limit ? 1 : 0,
                CURLOPT_USERAGENT => 'mintymcpserver media import',
            ]);
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $location = (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            $error = curl_error($curl);
            $errno = curl_errno($curl);
            // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5: dropping the handle frees it.
            unset($curl);
            fclose($file);

            if (false === $ok && in_array($errno, [CURLE_FILESIZE_EXCEEDED, CURLE_ABORTED_BY_CALLBACK], true)) {
                throw new InvalidArgumentsException(
                    sprintf('The file is larger than the %d MB still allowed for this call (%d MB per file).', intdiv($limit, 1024 * 1024), intdiv(self::MAX_BYTES, 1024 * 1024)),
                    'Give a smaller file, or import it in a call of its own.'
                );
            }
            if (false === $ok) {
                throw new ToolException(sprintf('The download failed: %s.', $error), 'Check that the URL is public and reachable, or give another one.');
            }
            if ($status >= 300 && $status < 400 && '' !== $location) {
                $url = $location;
                continue;
            }
            if (200 !== $status) {
                throw new InvalidArgumentsException(sprintf('The URL answered HTTP %d.', $status));
            }

            return;
        }

        throw new InvalidArgumentsException('Too many redirections.');
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        return PublicAddressGuard::resolve($host);
    }

    private function shopBaseUrl(int $idShop): string
    {
        // Not Shop::getBaseURL(): it only says https when the current request is secure.
        $link = \Context::getContext()->link ?? new \Link();

        return rtrim($link->getBaseLink($idShop, true), '/') . '/';
    }
}
