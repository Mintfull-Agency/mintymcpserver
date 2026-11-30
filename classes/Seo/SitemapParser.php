<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * Reads an XML sitemap or sitemap index (sitemaps.org protocol), network access off.
 */
final class SitemapParser
{
    /**
     * @return array{type: 'index'|'urlset'|'invalid', locations: list<string>}
     */
    public static function parse(string $xml): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        // No network, no entity expansion: a sitemap is plain data.
        $loaded = '' !== trim($xml) && $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $loaded ? $document->documentElement : null;
        if (null === $root || !in_array($root->localName, ['sitemapindex', 'urlset'], true)) {
            return ['type' => 'invalid', 'locations' => []];
        }
        $locations = [];
        foreach ($root->childNodes as $entry) {
            if (!$entry instanceof \DOMElement) {
                continue;
            }
            foreach ($entry->childNodes as $child) {
                if ($child instanceof \DOMElement && 'loc' === $child->localName && '' !== trim($child->textContent)) {
                    $locations[] = trim($child->textContent);
                }
            }
        }

        return ['type' => 'sitemapindex' === $root->localName ? 'index' : 'urlset', 'locations' => $locations];
    }

    /**
     * Up to $size items spread evenly over a list.
     *
     * @param list<string> $items
     *
     * @return list<string>
     */
    public static function sample(array $items, int $size): array
    {
        $count = count($items);
        if ($size <= 0 || 0 === $count) {
            return [];
        }
        if ($count <= $size) {
            return $items;
        }
        $sample = [];
        for ($i = 0; $i < $size; ++$i) {
            $sample[] = $items[(int) floor($i * $count / $size)];
        }

        return $sample;
    }
}
