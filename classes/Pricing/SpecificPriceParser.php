<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleRepository;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Turns the arguments of the specific price tools into checked SpecificPriceTerms, with the checks
 * of the back office form, before anything is written.
 */
class SpecificPriceParser
{
    /** from_quantity is a MEDIUMINT UNSIGNED column. */
    public const MAX_QUANTITY = 1000000;
    public const REDUCTION_TYPES = ['amount', 'percentage'];

    public function __construct(
        private readonly PriceRuleRepository $lookups,
        private readonly SpecificPriceRepository $prices,
    ) {
    }

    /**
     * @param int $idShop shop the terms are for: the token's shop, or 0 for every shop
     * @param array<string, mixed>|null $current the raw row of the specific price, for an update
     */
    public function parse(Args $args, int $idShop, int $contextShop, ?array $current = null): SpecificPriceTerms
    {
        $idCurrency = $this->currency($args, $contextShop, $current);
        $idCountry = $this->country($args, $current);
        $idGroup = (int) $args->int('group_id', (int) ($current['id_group'] ?? 0), 0);
        if ($idGroup > 0 && (null === $current || $args->has('group_id')) && !$this->lookups->groupOnShop($idGroup, $contextShop)) {
            throw new InvalidArgumentsException(sprintf('No customer group #%d on this shop.', $idGroup), 'Find it with customer_groups_list; 0 means every group.', ['group_id' => 'unknown']);
        }
        $idCustomer = (int) $args->int('customer_id', (int) ($current['id_customer'] ?? 0), 0);
        if ($idCustomer > 0 && (null === $current || $args->has('customer_id')) && !$this->prices->customerExists($idCustomer)) {
            throw new InvalidArgumentsException(sprintf('No customer #%d.', $idCustomer), 'Find it with customers_search; 0 means every customer.', ['customer_id' => 'unknown']);
        }
        $fromQuantity = (int) $args->int('from_quantity', (int) ($current['from_quantity'] ?? 1), 1, self::MAX_QUANTITY);
        $price = (float) $args->float('price', isset($current['price']) ? (float) $current['price'] : SpecificPriceTerms::NO_PRICE, -1);
        if ($price < 0 && SpecificPriceTerms::NO_PRICE !== $price) {
            throw new InvalidArgumentsException('price is a fixed price tax excluded, or -1 to keep the price of the product.', null, ['price' => 'invalid']);
        }
        $type = $this->reductionType($args, $current);
        if (null !== $current && $type !== (string) $current['reduction_type'] && !$args->has('reduction')) {
            // The number alone would change meaning: 20 % would become 20 in the currency.
            throw new InvalidArgumentsException(
                sprintf('reduction is required when reduction_type changes (now %s %s).', self::shownReduction($current), 'percentage' === (string) $current['reduction_type'] ? '%' : 'in the currency'),
                'Give the new reduction with its type: reduction_type "amount" and reduction 5 for 5 off, "percentage" and 20 for -20 %.',
                ['reduction' => 'required']
            );
        }
        $reduction = (float) $args->float('reduction', null === $current ? 0.0 : self::shownReduction($current), 0);
        if ('percentage' === $type && $reduction > 100) {
            throw new InvalidArgumentsException('A percentage reduction is at most 100 (20 = 20 %).', null, ['reduction' => 'above 100']);
        }
        if ($price < 0 && $reduction <= 0) {
            throw new InvalidArgumentsException(
                'The specific price would change nothing: give a reduction, or a fixed price.',
                'For "-20 %" give reduction_type "percentage" and reduction 20; for "5 € off" reduction_type "amount" and reduction 5.',
                ['reduction' => 'required']
            );
        }
        $reductionTax = (bool) $args->bool('reduction_tax', null === $current ? true : (bool) $current['reduction_tax']);
        $from = $this->date($args, 'date_from', false, $current['from'] ?? null);
        $to = $this->date($args, 'date_to', true, $current['to'] ?? null);
        if ('' !== $from && '' !== $to && $to < $from) {
            throw new InvalidArgumentsException('date_to is before date_from.', null, ['date_to' => 'before date_from']);
        }

        return new SpecificPriceTerms(
            null === $current ? $idShop : (int) $current['id_shop'],
            $idCurrency,
            $idCountry,
            $idGroup,
            $idCustomer,
            $fromQuantity,
            $price,
            $type,
            $reduction,
            $reductionTax,
            $from,
            $to
        );
    }

    /**
     * The terms of an existing specific price (a raw row), to compute its final price.
     *
     * @param array<string, mixed> $row
     */
    public static function termsOf(array $row): SpecificPriceTerms
    {
        return new SpecificPriceTerms(
            (int) $row['id_shop'],
            (int) $row['id_currency'],
            (int) $row['id_country'],
            (int) $row['id_group'],
            (int) $row['id_customer'],
            (int) $row['from_quantity'],
            (float) $row['price'] < 0 ? SpecificPriceTerms::NO_PRICE : (float) $row['price'],
            (string) $row['reduction_type'],
            self::shownReduction($row),
            (bool) $row['reduction_tax'],
            SpecificPriceTerms::date($row['from'] ?? ''),
            SpecificPriceTerms::date($row['to'] ?? '')
        );
    }

    /**
     * The reduction of a raw row as the tools take it: a percentage as shown in the back office.
     *
     * @param array<string, mixed> $row
     */
    public static function shownReduction(array $row): float
    {
        $reduction = (float) $row['reduction'];

        return 'percentage' === (string) $row['reduction_type'] ? round($reduction * 100, 4) : $reduction;
    }

    /**
     * @param array<string, mixed>|null $current
     */
    private function reductionType(Args $args, ?array $current): string
    {
        if (null !== $current) {
            return (string) $args->enum('reduction_type', self::REDUCTION_TYPES, (string) $current['reduction_type']);
        }
        $type = $args->enum('reduction_type', self::REDUCTION_TYPES);
        if (null === $type) {
            // "20" alone could be 20 % or 20 € off: the caller must say which.
            if ((float) $args->float('reduction', 0.0, 0) > 0) {
                throw new InvalidArgumentsException(
                    'reduction_type is required with a reduction: "percentage" (20 = 20 %) or "amount" (in the currency, tax included unless reduction_tax is false).',
                    null,
                    ['reduction_type' => 'required']
                );
            }
            $type = 'amount';
        }

        return $type;
    }

    /**
     * @param array<string, mixed>|null $current
     */
    private function currency(Args $args, int $idShop, ?array $current): int
    {
        if (!$args->has('currency')) {
            return (int) ($current['id_currency'] ?? 0);
        }
        $iso = trim((string) $args->string('currency', null, 3));
        if ('' === $iso) {
            return 0;
        }
        $id = $this->lookups->currencyId($iso, $idShop);
        if (null === $id) {
            throw new InvalidArgumentsException(sprintf('No currency "%s" on this shop.', $iso), 'Give an ISO code such as "EUR", or "" for every currency.', ['currency' => 'unknown']);
        }

        return $id;
    }

    /**
     * @param array<string, mixed>|null $current
     */
    private function country(Args $args, ?array $current): int
    {
        if (!$args->has('country')) {
            return (int) ($current['id_country'] ?? 0);
        }
        $iso = trim((string) $args->string('country', null, 3));
        if ('' === $iso) {
            return 0;
        }
        $id = $this->lookups->countryId($iso);
        if (null === $id) {
            throw new InvalidArgumentsException(sprintf('Unknown country "%s".', $iso), 'Give an ISO code such as "FR", or "" for every country.', ['country' => 'unknown']);
        }

        return $id;
    }

    /**
     * A date or date-time, "" for no limit (an empty string clears it on an update).
     */
    private function date(Args $args, string $key, bool $endOfDay, mixed $current): string
    {
        if (!$args->has($key)) {
            return SpecificPriceTerms::date($current);
        }
        if ('' === trim((string) $args->string($key))) {
            return '';
        }

        return (string) $args->dateTime($key, $endOfDay);
    }
}
