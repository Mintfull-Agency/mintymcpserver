<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo\Fetch;

/**
 * A page fetched from the shop, redirects followed within the shop's own domains.
 */
final class FetchResult
{
    public const OUTSIDE_SHOP = 'redirect_outside_shop';
    public const TOO_MANY_REDIRECTS = 'too_many_redirects';
    public const TIME_LIMIT = 'time_limit';
    public const REQUEST_LIMIT = 'request_limit';

    /**
     * @param list<array{url: string, status: int, location: string}> $redirects every hop followed or refused
     * @param string|null $stopped why the redirects were not followed to the end (one of the constants)
     * @param int $timeMs time the shop took to answer, every hop included
     */
    public function __construct(
        public readonly string $url,
        public readonly string $finalUrl,
        public readonly array $redirects,
        public readonly ?PageResponse $response,
        public readonly ?string $stopped = null,
        public readonly int $timeMs = 0,
    ) {
    }

    public function status(): int
    {
        return null === $this->response || null !== $this->stopped ? 0 : $this->response->status;
    }

    public function isOk(): bool
    {
        return 200 === $this->status();
    }

    public function error(): ?string
    {
        return $this->stopped ?? $this->response?->error;
    }
}
