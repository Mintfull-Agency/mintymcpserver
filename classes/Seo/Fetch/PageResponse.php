<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo\Fetch;

/**
 * The answer to one request: status 0 and an error when nothing answered.
 */
final class PageResponse
{
    /**
     * @param array<string, string> $headers lower-case name => last value
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly int $timeMs,
        public readonly bool $truncated = false,
        public readonly ?string $error = null,
    ) {
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function isHtml(): bool
    {
        return str_contains(strtolower((string) $this->header('content-type')), 'text/html');
    }
}
