<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

/**
 * Compares the structured data (JSON-LD Product) a product page prints with what the shop
 * holds: answer engines trust the page, so a stale price or availability there misleads them.
 */
final class SchemaComparison
{
    /**
     * @param list<array<string, mixed>> $objects JSON-LD objects of the page
     * @param array{name: string, brand: string, reference: string, ean13: string, upc: string, isbn: string, mpn: string, price: float, currency: string, availability: list<string>} $shop
     *
     * @return array{found: list<string>, product: ?array<string, mixed>, offer: ?array<string, mixed>, mismatches: list<array<string, mixed>>, missing: list<array{field: string, property: string}>}
     */
    public static function compare(array $objects, array $shop): array
    {
        $found = [];
        $product = null;
        foreach ($objects as $object) {
            $types = (array) ($object['@type'] ?? []);
            foreach ($types as $type) {
                $found[] = is_string($type) ? $type : 'unknown';
            }
            if (null === $product && in_array('Product', $types, true)) {
                $product = $object;
            }
        }
        if (null === $product) {
            return ['found' => array_values(array_unique($found)), 'product' => null, 'offer' => null, 'mismatches' => [], 'missing' => []];
        }

        $offer = self::offer($product['offers'] ?? null);
        $printed = [
            'name' => self::scalar($product['name'] ?? null),
            'brand' => self::scalar(is_array($product['brand'] ?? null) ? ($product['brand']['name'] ?? null) : ($product['brand'] ?? null)),
            'sku' => self::scalar($product['sku'] ?? null),
            'gtin' => self::scalar($product['gtin13'] ?? $product['gtin12'] ?? $product['gtin'] ?? $product['isbn'] ?? $product['gtin14'] ?? $product['gtin8'] ?? null),
            'mpn' => self::scalar($product['mpn'] ?? null),
            'image' => isset($product['image']),
            'description_length' => mb_strlen((string) self::scalar($product['description'] ?? null)),
        ];
        $printedOffer = null === $offer ? null : [
            'price' => self::scalar($offer['price'] ?? $offer['lowPrice'] ?? null),
            'currency' => self::scalar($offer['priceCurrency'] ?? null),
            'availability' => self::availability(self::scalar($offer['availability'] ?? null)),
        ];

        $mismatches = [];
        $missing = [];
        $gtin = '' !== $shop['ean13'] ? $shop['ean13'] : ('' !== $shop['upc'] ? $shop['upc'] : $shop['isbn']);
        $text = [
            'name' => [$printed['name'], $shop['name'], 'name'],
            'brand' => [$printed['brand'], $shop['brand'], 'brand'],
            'reference' => [$printed['sku'], $shop['reference'], 'sku'],
            'gtin' => [$printed['gtin'], $gtin, 'gtin13'],
            'mpn' => [$printed['mpn'], $shop['mpn'], 'mpn'],
        ];
        foreach ($text as $field => [$onPage, $inShop, $property]) {
            if ('' === trim($inShop)) {
                continue;
            }
            if (null === $onPage || '' === trim($onPage)) {
                $missing[] = ['field' => $field, 'property' => $property];
            } elseif (!self::sameText($field, $onPage, $inShop)) {
                $mismatches[] = ['field' => $field, 'printed' => $onPage, 'in_shop' => $inShop];
            }
        }
        if (null === $printedOffer) {
            $missing[] = ['field' => 'price', 'property' => 'offers'];
        } else {
            if (null === $printedOffer['price'] || !is_numeric($printedOffer['price'])) {
                $missing[] = ['field' => 'price', 'property' => 'offers.price'];
            } elseif (abs((float) $printedOffer['price'] - $shop['price']) >= 0.01) {
                $mismatches[] = ['field' => 'price', 'printed' => (float) $printedOffer['price'], 'in_shop' => round($shop['price'], 2)];
            }
            if (null !== $printedOffer['currency'] && strtoupper($printedOffer['currency']) !== strtoupper($shop['currency'])) {
                $mismatches[] = ['field' => 'currency', 'printed' => $printedOffer['currency'], 'in_shop' => $shop['currency']];
            }
            if (null === $printedOffer['availability']) {
                $missing[] = ['field' => 'availability', 'property' => 'offers.availability'];
            } elseif (!in_array($printedOffer['availability'], $shop['availability'], true)) {
                $mismatches[] = ['field' => 'availability', 'printed' => $printedOffer['availability'], 'in_shop' => implode(' or ', $shop['availability'])];
            }
        }

        return [
            'found' => array_values(array_unique($found)),
            'product' => $printed,
            'offer' => $printedOffer,
            'mismatches' => $mismatches,
            'missing' => $missing,
        ];
    }

    /**
     * The availability the storefront prints for the shop's stock situation.
     *
     * @return list<string>
     */
    public static function expectedAvailability(bool $active, bool $stockManaged, int $quantity, bool $orderableOutOfStock): array
    {
        if (!$active) {
            return ['Discontinued'];
        }
        if (!$stockManaged || $quantity > 0) {
            return ['InStock'];
        }

        return $orderableOutOfStock ? ['BackOrder', 'PreOrder', 'InStock'] : ['OutOfStock'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function offer(mixed $offers): ?array
    {
        if (!is_array($offers) || [] === $offers) {
            return null;
        }
        if (array_is_list($offers)) {
            return is_array($offers[0]) ? $offers[0] : null;
        }

        /** @var array<string, mixed> $offers */
        return $offers;
    }

    private static function availability(?string $value): ?string
    {
        if (null === $value) {
            return null;
        }

        return (string) preg_replace('#^https?://schema\.org/#i', '', trim($value));
    }

    private static function scalar(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * A product name may be completed on the page (combination attributes): it only has to contain the shop's.
     */
    private static function sameText(string $field, string $printed, string $inShop): bool
    {
        $printed = mb_strtolower(trim(html_entity_decode($printed, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $inShop = mb_strtolower(trim($inShop));

        return 'name' === $field ? str_contains($printed, $inShop) : $printed === $inShop;
    }
}
