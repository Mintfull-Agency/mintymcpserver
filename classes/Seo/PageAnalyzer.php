<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

use Mintfull\MintyMcpServer\Seo\Fetch\ShopFetcher;

/**
 * What a search engine reads on an HTML page: title, meta description, robots directives,
 * canonical, hreflang, headings, images without alternative text, links, JSON-LD, words.
 */
final class PageAnalyzer
{
    private const MAX_HEADINGS = 100;
    private const MAX_LINKS = 2000;

    /**
     * @return array{title: ?string, meta_description: ?string, meta_robots: ?string, canonical: ?string, hreflang: list<array{language: string, url: string}>, headings: list<array{level: int, text: string}>, images: array{count: int, without_alt: int, without_alt_sources: list<string>}, links: list<string>, json_ld: list<array<string, mixed>>, json_ld_errors: int, word_count: int}
     */
    public static function analyze(string $html, string $pageUrl): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // The meta charset tag is not always first: declare UTF-8, what PrestaShop serves.
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($document);

        $title = self::first($xpath, '//head/title') ?? self::first($xpath, '//title');
        $hreflang = [];
        foreach (self::nodes($xpath, '//link[@rel="alternate"][@hreflang]') as $link) {
            $hreflang[] = ['language' => $link->getAttribute('hreflang'), 'url' => ShopFetcher::resolveRelative($pageUrl, $link->getAttribute('href'))];
        }
        $headings = [];
        foreach (self::nodes($xpath, '//h1|//h2|//h3') as $heading) {
            if (count($headings) >= self::MAX_HEADINGS) {
                break;
            }
            $headings[] = ['level' => (int) substr($heading->nodeName, 1), 'text' => self::text($heading->textContent)];
        }
        $images = ['count' => 0, 'without_alt' => 0, 'without_alt_sources' => []];
        foreach (self::nodes($xpath, '//img') as $image) {
            ++$images['count'];
            if (!$image->hasAttribute('alt') || ('' === trim($image->getAttribute('alt')) && 'presentation' !== $image->getAttribute('role'))) {
                ++$images['without_alt'];
                if (count($images['without_alt_sources']) < 20) {
                    $images['without_alt_sources'][] = $image->getAttribute('src') ?: $image->getAttribute('data-src');
                }
            }
        }
        $links = [];
        foreach (self::nodes($xpath, '//a[@href]') as $anchor) {
            $href = trim($anchor->getAttribute('href'));
            if ('' === $href || str_starts_with($href, '#') || 1 === preg_match('/^(mailto|tel|javascript|data):/i', $href)) {
                continue;
            }
            $links[ShopFetcher::resolveRelative($pageUrl, $href)] = true;
            if (count($links) >= self::MAX_LINKS) {
                break;
            }
        }
        $jsonLd = [];
        $jsonErrors = 0;
        foreach (self::nodes($xpath, '//script[@type="application/ld+json"]') as $script) {
            $decoded = json_decode(trim($script->textContent), true);
            if (!is_array($decoded)) {
                ++$jsonErrors;
                continue;
            }
            foreach (self::flatten($decoded) as $object) {
                $jsonLd[] = $object;
            }
        }
        $canonical = self::attribute($xpath, '//link[@rel="canonical"]', 'href');

        return [
            'title' => null === $title ? null : self::text($title),
            'meta_description' => self::attribute($xpath, '//meta[@name="description"]', 'content'),
            'meta_robots' => self::attribute($xpath, '//meta[@name="robots"]', 'content'),
            'canonical' => null === $canonical ? null : ShopFetcher::resolveRelative($pageUrl, $canonical),
            'hreflang' => $hreflang,
            'headings' => $headings,
            'images' => $images,
            'links' => array_keys($links),
            'json_ld' => $jsonLd,
            'json_ld_errors' => $jsonErrors,
            'word_count' => self::bodyWords($xpath),
        ];
    }

    /**
     * Whether robots directives (meta tag or X-Robots-Tag header) forbid indexing, for every robot or for one.
     */
    public static function isNoindex(?string $directives, ?string $robot = null): bool
    {
        foreach (explode(',', (string) $directives) as $directive) {
            $directive = strtolower(trim($directive));
            if (null !== $robot && str_starts_with($directive, strtolower($robot) . ':')) {
                $directive = trim(substr($directive, strlen($robot) + 1));
            }
            if (in_array($directive, ['noindex', 'none'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The JSON-LD objects of a block: a list, a @graph, or one object, nested objects kept as they are.
     *
     * @param array<mixed> $decoded
     *
     * @return list<array<string, mixed>>
     */
    private static function flatten(array $decoded): array
    {
        if (array_is_list($decoded)) {
            return array_values(array_merge(...array_map(static fn ($item): array => is_array($item) ? self::flatten($item) : [], $decoded)));
        }
        if (isset($decoded['@graph']) && is_array($decoded['@graph'])) {
            return self::flatten($decoded['@graph']);
        }

        /** @var array<string, mixed> $decoded */
        return [$decoded];
    }

    private static function bodyWords(\DOMXPath $xpath): int
    {
        $body = self::nodes($xpath, '//body')[0] ?? null;
        if (null === $body) {
            return 0;
        }
        foreach (self::nodes($xpath, '//body//script|//body//style|//body//noscript|//body//template') as $node) {
            $node->parentNode?->removeChild($node);
        }

        return TextChecks::words((string) $body->ownerDocument?->saveHTML($body));
    }

    private static function first(\DOMXPath $xpath, string $query): ?string
    {
        $node = self::nodes($xpath, $query)[0] ?? null;

        return null === $node ? null : $node->textContent;
    }

    private static function attribute(\DOMXPath $xpath, string $query, string $attribute): ?string
    {
        $node = self::nodes($xpath, $query)[0] ?? null;

        return null === $node || !$node->hasAttribute($attribute) ? null : trim($node->getAttribute($attribute));
    }

    /**
     * @return list<\DOMElement>
     */
    private static function nodes(\DOMXPath $xpath, string $query): array
    {
        $result = $xpath->query($query);
        $nodes = [];
        foreach (false === $result ? [] : $result as $node) {
            if ($node instanceof \DOMElement) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    private static function text(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
