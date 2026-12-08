<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Selection of products, as the agent describes it. Every criterion given must match;
 * inside a list, any value matches.
 */
final class ProductFilter
{
    public const CRITERIA = [
        'product_ids', 'references', 'eans', 'manufacturer_ids', 'supplier_ids', 'category_ids', 'name_contains',
        'description_contains', 'features', 'price_min', 'price_max', 'in_stock', 'active', 'has_images', 'carrier_ids', 'has_carriers',
    ];

    /**
     * @param list<int> $productIds
     * @param list<string> $references product or combination references
     * @param list<string> $eans product or combination EAN-13
     * @param list<int> $manufacturerIds
     * @param list<int> $supplierIds
     * @param list<int> $categoryIds
     * @param list<array{feature: string, value: string}> $features
     * @param list<int> $carrierIds carriers ticked on the product (any of them), by id
     */
    private function __construct(
        public readonly array $productIds,
        public readonly array $references,
        public readonly array $eans,
        public readonly array $manufacturerIds,
        public readonly array $supplierIds,
        public readonly array $categoryIds,
        public readonly string $nameContains,
        public readonly string $descriptionContains,
        public readonly array $features,
        public readonly ?float $priceMin,
        public readonly ?float $priceMax,
        public readonly ?bool $inStock,
        public readonly ?bool $active,
        public readonly ?bool $hasImages,
        public readonly array $carrierIds,
        public readonly ?bool $hasCarriers,
    ) {
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @throws InvalidArgumentsException on an unknown criterion or a wrong value
     */
    public static function fromArray(array $filters): self
    {
        $unknown = array_diff(array_map('strval', array_keys($filters)), self::CRITERIA);
        if ([] !== $unknown) {
            throw self::invalid(sprintf('Unknown criteria: %s. Known: %s.', implode(', ', $unknown), implode(', ', self::CRITERIA)));
        }
        $priceMin = self::number($filters['price_min'] ?? null, 'price_min');
        $priceMax = self::number($filters['price_max'] ?? null, 'price_max');
        if (null !== $priceMin && null !== $priceMax && $priceMin > $priceMax) {
            throw self::invalid('price_min is above price_max.');
        }

        return new self(
            self::ids($filters['product_ids'] ?? null, 'product_ids'),
            self::strings($filters['references'] ?? null, 'references'),
            self::strings($filters['eans'] ?? null, 'eans'),
            self::ids($filters['manufacturer_ids'] ?? null, 'manufacturer_ids'),
            self::ids($filters['supplier_ids'] ?? null, 'supplier_ids'),
            self::ids($filters['category_ids'] ?? null, 'category_ids'),
            self::text($filters['name_contains'] ?? null, 'name_contains'),
            self::text($filters['description_contains'] ?? null, 'description_contains'),
            self::features($filters['features'] ?? null),
            $priceMin,
            $priceMax,
            self::flag($filters['in_stock'] ?? null, 'in_stock'),
            self::flag($filters['active'] ?? null, 'active'),
            self::flag($filters['has_images'] ?? null, 'has_images'),
            self::ids($filters['carrier_ids'] ?? null, 'carrier_ids'),
            self::flag($filters['has_carriers'] ?? null, 'has_carriers'),
        );
    }

    public function isEmpty(): bool
    {
        return [] === $this->productIds && [] === $this->references && [] === $this->eans && [] === $this->manufacturerIds
            && [] === $this->supplierIds && [] === $this->categoryIds && '' === $this->nameContains
            && '' === $this->descriptionContains && [] === $this->features && null === $this->priceMin
            && null === $this->priceMax && null === $this->inStock && null === $this->active
            && null === $this->hasImages && [] === $this->carrierIds && null === $this->hasCarriers;
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $value, string $name): array
    {
        $ids = [];
        foreach (self::listOf($value, $name) as $id) {
            if (!is_numeric($id) || (int) $id <= 0) {
                throw self::invalid(sprintf('%s takes positive ids.', $name));
            }
            $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value, string $name): array
    {
        $strings = [];
        foreach (self::listOf($value, $name) as $item) {
            if (!is_scalar($item)) {
                throw self::invalid(sprintf('%s takes texts.', $name));
            }
            if ('' !== trim((string) $item)) {
                $strings[] = trim((string) $item);
            }
        }

        return array_values(array_unique($strings));
    }

    /**
     * @return list<mixed>
     */
    private static function listOf(mixed $value, string $name): array
    {
        if (null === $value) {
            return [];
        }
        if (is_scalar($value)) {
            return [$value];
        }
        if (!is_array($value)) {
            throw self::invalid(sprintf('%s takes a list.', $name));
        }

        return array_values($value);
    }

    private static function text(mixed $value, string $name): string
    {
        if (null !== $value && !is_scalar($value)) {
            throw self::invalid(sprintf('%s takes a text.', $name));
        }

        return trim((string) $value);
    }

    private static function number(mixed $value, string $name): ?float
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if (!is_numeric($value) || (float) $value < 0) {
            throw self::invalid(sprintf('%s takes a positive number.', $name));
        }

        return (float) $value;
    }

    private static function flag(mixed $value, string $name): ?bool
    {
        if (null === $value) {
            return null;
        }
        if (!is_bool($value)) {
            throw self::invalid(sprintf('%s takes true or false.', $name));
        }

        return $value;
    }

    /**
     * @return list<array{feature: string, value: string}>
     */
    private static function features(mixed $value): array
    {
        $features = [];
        foreach (self::listOf($value, 'features') as $pair) {
            if (!is_array($pair) || !is_scalar($pair['feature'] ?? null) || !is_scalar($pair['value'] ?? null)
                || '' === trim((string) $pair['feature']) || '' === trim((string) $pair['value'])) {
                throw self::invalid('features takes a list of {"feature": name, "value": value}.');
            }
            $features[] = ['feature' => trim((string) $pair['feature']), 'value' => trim((string) $pair['value'])];
        }

        return $features;
    }

    private static function invalid(string $message): InvalidArgumentsException
    {
        return new InvalidArgumentsException('filter: ' . $message, 'Fix the filter and call the tool again. Nothing was changed.', ['filter' => $message]);
    }
}
