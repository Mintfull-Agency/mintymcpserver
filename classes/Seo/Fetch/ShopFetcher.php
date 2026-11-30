<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo\Fetch;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Support\PublicAddressGuard;

/**
 * Fetches public pages of one shop, as a visitor without any session, and nothing else:
 * HTTPS only, the shop's own domains only (redirects included), public addresses only,
 * with limits on size, time and number of requests per tool call.
 */
class ShopFetcher
{
    public const USER_AGENT = 'Mozilla/5.0 (compatible; MintyMcpServer-SeoAudit/1.0; +PrestaShop module mintymcpserver)';
    public const MAX_REDIRECTS = 5;
    public const REQUEST_TIMEOUT = 10;
    public const MAX_BYTES = 2 * 1024 * 1024;

    private const NOT_PUBLIC_HINT = 'The shop domain must resolve to a public address: public page audits never reach a private network.';

    /** @var array<string, string> address checked for each host */
    private array $addresses = [];
    private float $deadline;
    private int $requests = 0;

    /**
     * @param list<string> $hosts allowed hosts, lower case, with ":port" when not 443
     * @param string $origin https://main-domain, without a trailing slash
     * @param \Closure(string): list<string> $resolver host => addresses
     */
    public function __construct(
        private readonly PageClient $client,
        private readonly \Closure $resolver,
        private readonly array $hosts,
        private readonly string $origin,
        private readonly int $budgetSeconds = 60,
        private readonly int $maxRequests = 250,
    ) {
        $this->deadline = microtime(true) + $budgetSeconds;
    }

    /**
     * @return list<string>
     */
    public function hosts(): array
    {
        return $this->hosts;
    }

    public function origin(): string
    {
        return $this->origin;
    }

    /**
     * A full https address of the shop from an address or a path from the domain root.
     *
     * @throws InvalidArgumentsException
     */
    public function absolute(string $urlOrPath): string
    {
        $value = trim($urlOrPath);
        if ('' === $value || str_contains($value, '\\') || 1 === preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentsException('Give an address of this shop (https://...) or a path from its root, e.g. "/en/3-clothes".');
        }
        if (str_starts_with($value, '/') && !str_starts_with($value, '//')) {
            $value = $this->origin . $value;
        }
        $value = self::encode((string) preg_replace('/#.*$/s', '', $value));
        $parts = parse_url($value);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentsException('Give an address of this shop (https://...) or a path from its root, e.g. "/en/3-clothes".');
        }
        if ('https' !== strtolower($parts['scheme'])) {
            throw new InvalidArgumentsException('Only https addresses of the shop are fetched.', 'Use the https address of the page.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentsException('An address with credentials is refused.');
        }
        if (!$this->isShopUrl($value)) {
            throw new InvalidArgumentsException(
                sprintf('This is not an address of this shop. Its domains: %s.', implode(', ', $this->hosts)),
                'Only the public pages of this shop can be audited.'
            );
        }

        return $value;
    }

    /**
     * Whether an address is https on one of the shop's own domains.
     */
    public function isShopUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (false === $parts || 'https' !== strtolower((string) ($parts['scheme'] ?? '')) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return in_array(self::hostKey($parts), $this->hosts, true);
    }

    /**
     * Fetches a page of the shop, following its redirects within the shop's domains.
     *
     * @throws InvalidArgumentsException when a domain of the shop does not resolve to a public address
     */
    public function fetch(string $url, int $maxBytes = self::MAX_BYTES): FetchResult
    {
        $timeMs = 0;
        $redirects = [];
        $current = $url;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; ++$hop) {
            if (!$this->isShopUrl($current)) {
                return new FetchResult($url, $current, $redirects, null, FetchResult::OUTSIDE_SHOP, $timeMs);
            }
            $remaining = (int) floor($this->deadline - microtime(true));
            if ($remaining < 1) {
                return new FetchResult($url, $current, $redirects, null, FetchResult::TIME_LIMIT, $timeMs);
            }
            if (++$this->requests > $this->maxRequests) {
                return new FetchResult($url, $current, $redirects, null, FetchResult::REQUEST_LIMIT, $timeMs);
            }
            $response = $this->client->get($current, $this->address($current), min(self::REQUEST_TIMEOUT, $remaining), $maxBytes, self::USER_AGENT);
            $timeMs += $response->timeMs;
            $location = (string) $response->header('location');
            if ($response->status < 300 || $response->status >= 400 || '' === $location) {
                return new FetchResult($url, $current, $redirects, $response, null, $timeMs);
            }
            $next = self::resolveRelative($current, $location);
            $redirects[] = ['url' => $current, 'status' => $response->status, 'location' => $next];
            if (!$this->isShopUrl($next)) {
                return new FetchResult($url, $next, $redirects, $response, FetchResult::OUTSIDE_SHOP, $timeMs);
            }
            $current = $next;
        }

        return new FetchResult($url, $current, $redirects, null, FetchResult::TOO_MANY_REDIRECTS, $timeMs);
    }

    /**
     * Refuses a page the shop keeps behind HTTP authentication (a pre-production password).
     *
     * @throws ToolException
     */
    public static function assertNotBehindAuth(FetchResult $result): void
    {
        if (null !== $result->response && 401 === $result->response->status) {
            throw new ToolException(
                'The shop answered 401: it is behind an HTTP password (a pre-production?), which public page audits do not pass.',
                'Run the audit on the public production shop, or ask the host to lift the password for the audit.'
            );
        }
    }

    public function timeLeft(): bool
    {
        return $this->deadline - microtime(true) >= 1 && $this->requests < $this->maxRequests;
    }

    /**
     * An absolute address from a link or a Location header, relative to the page it was found on.
     */
    public static function resolveRelative(string $base, string $link): string
    {
        $link = trim($link);
        if (1 === preg_match('#^[a-z][a-z0-9+.-]*:#i', $link)) {
            return self::encode((string) preg_replace('/#.*$/s', '', $link));
        }
        $parts = parse_url($base);
        if (false === $parts) {
            return $link;
        }
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $link = (string) preg_replace('/#.*$/s', '', $link);
        if (str_starts_with($link, '//')) {
            $absolute = ($parts['scheme'] ?? 'https') . ':' . $link;
        } elseif (str_starts_with($link, '/')) {
            $absolute = $origin . $link;
        } elseif ('' === $link) {
            $absolute = $base;
        } elseif (str_starts_with($link, '?')) {
            $absolute = $origin . ($parts['path'] ?? '/') . $link;
        } else {
            $directory = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/');
            $absolute = $origin . self::removeDots($directory . $link);
        }

        return self::encode((string) preg_replace('/#.*$/s', '', $absolute));
    }

    /**
     * The checked address of the host of a URL, resolved once per host.
     *
     * @throws InvalidArgumentsException
     */
    private function address(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!isset($this->addresses[$host])) {
            $ips = ($this->resolver)(trim($host, '[]'));
            PublicAddressGuard::assertPublic($host, $ips, self::NOT_PUBLIC_HINT);
            $this->addresses[$host] = $ips[0];
        }

        return $this->addresses[$host];
    }

    /**
     * @param array<string, int|string> $parts
     */
    private static function hostKey(array $parts): string
    {
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? 443);

        return 443 === $port ? $host : $host . ':' . $port;
    }

    /**
     * Percent-encodes what a browser would (spaces, accents), leaving existing escapes alone.
     */
    private static function encode(string $url): string
    {
        return (string) preg_replace_callback(
            '/[^\x21-\x7E]|%(?![0-9A-Fa-f]{2})/',
            static fn (array $match): string => rawurlencode($match[0]),
            $url
        );
    }

    private static function removeDots(string $path): string
    {
        $query = '';
        if (false !== ($position = strpos($path, '?'))) {
            $query = substr($path, $position);
            $path = substr($path, 0, $position);
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment) {
                array_pop($segments);
            } elseif ('.' !== $segment) {
                $segments[] = $segment;
            }
        }
        $result = implode('/', $segments);

        return (str_starts_with($result, '/') ? $result : '/' . $result) . $query;
    }
}
