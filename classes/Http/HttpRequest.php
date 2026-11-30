<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Http;

final class HttpRequest
{
    /**
     * @param array<string, string> $headers lower-cased header names
     */
    public function __construct(
        public readonly string $method,
        public readonly array $headers,
        public readonly string $body,
        public readonly string $clientIp,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Builds the request from PHP globals, including the usual Authorization
     * header workarounds for Apache + PHP-FPM/CGI setups.
     */
    public static function fromGlobals(string $clientIp, int $maxBodyBytes): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            $key = (string) $key;
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }

        if (!isset($headers['authorization'])) {
            $fallback = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
            if (!is_string($fallback) && function_exists('getallheaders')) {
                foreach (getallheaders() as $name => $value) {
                    if (0 === strcasecmp((string) $name, 'Authorization')) {
                        $fallback = (string) $value;
                    }
                }
            }
            if (is_string($fallback) && '' !== $fallback) {
                $headers['authorization'] = $fallback;
            }
        }

        $body = '';
        $stream = fopen('php://input', 'rb');
        if (false !== $stream) {
            // Read one byte more than allowed to detect oversized bodies.
            $body = (string) stream_get_contents($stream, $maxBodyBytes + 1);
            fclose($stream);
        }

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $headers,
            $body,
            $clientIp
        );
    }
}
