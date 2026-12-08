<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

/**
 * The checked terms of a specific price, before it is written: who it is for (shop, currency,
 * country, group, customer), from which quantity, when, and what it does to the price.
 *
 * The percentage is kept as shown in the back office (20 = 20 %); SpecificPriceWriter stores the
 * fraction PrestaShop expects (0.2). Dates are "" when open ended.
 */
final class SpecificPriceTerms
{
    public const NO_PRICE = -1.0;

    public function __construct(
        public readonly int $idShop,
        public readonly int $idCurrency,
        public readonly int $idCountry,
        public readonly int $idGroup,
        public readonly int $idCustomer,
        public readonly int $fromQuantity,
        public readonly float $price,
        public readonly string $reductionType,
        public readonly float $reduction,
        public readonly bool $reductionTax,
        public readonly string $from,
        public readonly string $to,
    ) {
    }

    public function hasFixedPrice(): bool
    {
        return $this->price >= 0;
    }

    /**
     * Whether an existing specific price row of the same product and combination targets the same
     * buyers, from the same quantity, at a time these terms also run: PrestaShop would then pick one
     * of the two by their dates only, which the merchant rarely means.
     *
     * @param array<string, mixed> $row a specific_price row (raw columns)
     */
    public function overlaps(array $row): bool
    {
        if ((int) $row['id_shop'] !== $this->idShop
            || (int) $row['id_currency'] !== $this->idCurrency
            || (int) $row['id_country'] !== $this->idCountry
            || (int) $row['id_group'] !== $this->idGroup
            || (int) $row['id_customer'] !== $this->idCustomer
            || (int) $row['from_quantity'] !== $this->fromQuantity
        ) {
            return false;
        }

        return self::periodsMeet($this->from, $this->to, self::date($row['from'] ?? ''), self::date($row['to'] ?? ''));
    }

    /**
     * Whether two periods share at least one moment; "" is an open end.
     */
    public static function periodsMeet(string $fromA, string $toA, string $fromB, string $toB): bool
    {
        return ('' === $fromA || '' === $toB || $fromA <= $toB) && ('' === $fromB || '' === $toA || $fromB <= $toA);
    }

    /**
     * A date column as the terms keep it: "" for the zero date PrestaShop writes for "no limit".
     */
    public static function date(mixed $value): string
    {
        $value = is_string($value) ? trim($value) : '';

        return '' === $value || str_starts_with($value, '0000-00-00') ? '' : $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'all_shops' => 0 === $this->idShop,
            'id_shop' => $this->idShop,
            'id_currency' => $this->idCurrency,
            'id_country' => $this->idCountry,
            'group_id' => $this->idGroup,
            'customer_id' => $this->idCustomer,
            'from_quantity' => $this->fromQuantity,
            'fixed_price_tax_excl' => $this->hasFixedPrice() ? $this->price : null,
            'reduction_type' => $this->reductionType,
            'reduction' => $this->reduction,
            'reduction_tax' => $this->reductionTax,
            'date_from' => '' === $this->from ? null : $this->from,
            'date_to' => '' === $this->to ? null : $this->to,
        ];
    }
}
