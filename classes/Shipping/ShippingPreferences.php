<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Shipping;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\History\OwnSettings;

/**
 * The shop-wide shipping preferences of Shipping > Preferences: free shipping from an amount or a
 * weight, the handling charge and the carrier options (default carrier, sort of the carrier list).
 *
 * As the core reads them (Cart::getPackageShippingCost()): shipping is free when the order total,
 * tax included, after discounts and without shipping, reaches PS_SHIPPING_FREE_PRICE (converted to
 * the currency of the cart), or when the cart weight reaches PS_SHIPPING_FREE_WEIGHT; 0 turns each
 * rule off. The handling charge (tax excluded) is added to the carriers that have
 * shipping_handling on.
 */
class ShippingPreferences
{
    /** Argument => configuration key. */
    public const KEYS = [
        'free_shipping_from_amount' => OwnSettings::SHIPPING_FREE_PRICE,
        'free_shipping_from_weight' => OwnSettings::SHIPPING_FREE_WEIGHT,
        'handling_charge' => OwnSettings::SHIPPING_HANDLING,
        'default_carrier' => OwnSettings::CARRIER_DEFAULT,
        'carrier_sort' => OwnSettings::CARRIER_DEFAULT_SORT,
        'carrier_sort_order' => OwnSettings::CARRIER_DEFAULT_ORDER,
    ];

    /** Values of PS_CARRIER_DEFAULT that are not a carrier (AdminShipping options). */
    public const DEFAULT_CARRIER_CHOICES = ['best_price' => -1, 'best_grade' => -2];
    /** Carrier::SORT_BY_PRICE, SORT_BY_POSITION. */
    public const SORTS = ['price' => 0, 'position' => 1];
    /** Carrier::SORT_BY_ASC, SORT_BY_DESC. */
    public const ORDERS = ['asc' => 0, 'desc' => 1];

    private const AMOUNTS = ['free_shipping_from_amount', 'free_shipping_from_weight', 'handling_charge'];
    private const MAX_AMOUNT = 1_000_000_000;

    public function __construct(
        private readonly ShippingSettingsStore $store,
        private readonly CarrierReader $carriers,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $idShop): array
    {
        $values = $this->values($idShop);
        $levels = [];
        foreach (self::KEYS as $name => $key) {
            $levels[$name] = $this->store->level($key, $idShop);
        }
        $default = (int) $this->store->get(self::KEYS['default_carrier'], $idShop);

        return [
            'id_shop' => $idShop,
            'settings' => $values,
            'defined_at' => $levels,
            'default_carrier_name' => $default > 0 ? (string) ($this->carriers->row($default)['name'] ?? '') : '',
            'units' => ['currency' => $this->store->currency(), 'weight' => $this->store->weightUnit()],
            'notes' => [
                'free_shipping_from_amount: the order total tax included, after discounts and without shipping, in the default currency (converted to the currency of the cart); 0 = off.',
                'free_shipping_from_weight: the cart weight; 0 = off.',
                'handling_charge: tax excluded, added to the carriers whose shipping_handling is on (carrier_get).',
                'Carriers marked free (is_free) are free whatever these settings say.',
            ],
            'scope' => $this->store->multistore()
                ? 'Multistore: written for this shop only; the other shops keep their value.'
                : 'Single shop: written for the whole shop.',
        ];
    }

    /**
     * Checks the arguments given, returns the settings that would change, before and after.
     *
     * @param array<string, mixed> $changes argument => raw value, KEYS only
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentsException
     * @throws NotFoundException
     */
    public function update(int $idShop, array $changes, bool $dryRun): array
    {
        if ([] === $changes) {
            throw new InvalidArgumentsException(
                'Nothing to change.',
                'Give at least one of: ' . implode(', ', array_keys(self::KEYS)) . '.',
                ['settings' => 'required']
            );
        }
        $before = $this->values($idShop);
        $stored = [];
        $after = $before;
        foreach ($changes as $name => $raw) {
            if (!isset(self::KEYS[$name])) {
                throw new InvalidArgumentsException(sprintf('Unknown shipping setting "%s".', $name));
            }
            [$value, $display] = $this->parse($name, $raw, $idShop);
            $stored[$name] = $value;
            $after[$name] = $display;
        }

        $changed = array_values(array_filter(array_keys($stored), static fn (string $name): bool => $before[$name] !== $after[$name]));
        $result = [
            'dry_run' => $dryRun,
            'id_shop' => $idShop,
            'changed' => $changed,
            'before' => CarrierState::jsonObject(array_intersect_key($before, array_flip($changed))),
            'after' => CarrierState::jsonObject(array_intersect_key($after, array_flip($changed))),
            'scope' => $this->store->multistore() ? 'this shop' : 'all shops',
        ];
        if ($dryRun || [] === $changed) {
            return $result;
        }
        foreach ($changed as $name) {
            $this->store->set(self::KEYS[$name], $stored[$name], $idShop);
        }

        return $result;
    }

    /**
     * @return array<string, mixed> argument => value as the tool shows it
     */
    private function values(int $idShop): array
    {
        $values = [];
        foreach (self::AMOUNTS as $name) {
            $values[$name] = CarrierState::number($this->store->get(self::KEYS[$name], $idShop));
        }
        $default = (int) $this->store->get(self::KEYS['default_carrier'], $idShop);
        $values['default_carrier'] = array_search($default, self::DEFAULT_CARRIER_CHOICES, true) ?: $default;
        $values['carrier_sort'] = array_search((int) $this->store->get(self::KEYS['carrier_sort'], $idShop), self::SORTS, true) ?: 'price';
        $values['carrier_sort_order'] = array_search((int) $this->store->get(self::KEYS['carrier_sort_order'], $idShop), self::ORDERS, true) ?: 'asc';

        return $values;
    }

    /**
     * @return array{0: string, 1: mixed} the stored value, and the value as the tool shows it
     */
    private function parse(string $name, mixed $raw, int $idShop): array
    {
        if (in_array($name, self::AMOUNTS, true)) {
            if (is_string($raw) && is_numeric(trim($raw))) {
                $raw = (float) trim($raw);
            }
            if ((!is_int($raw) && !is_float($raw)) || !is_finite((float) $raw) || $raw < 0 || $raw > self::MAX_AMOUNT) {
                throw new InvalidArgumentsException(
                    sprintf('Argument "%s" must be a number from 0 to %d.', $name, self::MAX_AMOUNT),
                    'free_shipping_from_amount and free_shipping_from_weight: 0 turns the rule off.',
                    [$name => 'invalid']
                );
            }
            $value = CarrierState::number($raw);

            return [self::text($value), $value];
        }
        if ('carrier_sort' === $name || 'carrier_sort_order' === $name) {
            $choices = 'carrier_sort' === $name ? self::SORTS : self::ORDERS;
            if (!is_string($raw) || !isset($choices[$raw])) {
                throw new InvalidArgumentsException(sprintf('Argument "%s" must be one of: %s.', $name, implode(', ', array_keys($choices))), null, [$name => 'invalid']);
            }

            return [(string) $choices[$raw], $raw];
        }

        // default_carrier: a carrier id, best_price or best_grade.
        if (is_string($raw) && isset(self::DEFAULT_CARRIER_CHOICES[$raw])) {
            return [(string) self::DEFAULT_CARRIER_CHOICES[$raw], $raw];
        }
        if (is_string($raw) && ctype_digit($raw)) {
            $raw = (int) $raw;
        }
        if (!is_int($raw) || $raw <= 0) {
            throw new InvalidArgumentsException(
                'Argument "default_carrier" must be a carrier id, "best_price" or "best_grade".',
                'carriers_list gives the ids of the carriers.',
                ['default_carrier' => 'invalid']
            );
        }

        return [(string) $this->checkedCarrier($raw, $idShop), $raw];
    }

    /**
     * The default carrier must be an enabled carrier of the shop, in its version in use (the list
     * of the back office: Carrier::getCarriers() with active carriers only).
     */
    private function checkedCarrier(int $idCarrier, int $idShop): int
    {
        $row = $this->carriers->row($idCarrier);
        if (null === $row) {
            throw new NotFoundException(sprintf('Carrier %d not found.', $idCarrier));
        }
        if ((bool) $row['deleted']) {
            $live = $this->carriers->liveVersion((int) $row['id_reference']);
            throw new InvalidArgumentsException(
                sprintf('Carrier %d is an old version of "%s".', $idCarrier, (string) $row['name']),
                null === $live ? 'This carrier was deleted.' : sprintf('Use its version in use, id %d.', $live),
                ['default_carrier' => 'old_version']
            );
        }
        if (!(bool) $row['active']) {
            throw new InvalidArgumentsException(
                sprintf('Carrier %d ("%s") is disabled: only an enabled carrier can be the default one.', $idCarrier, (string) $row['name']),
                'Enable it first with carrier_set_active.',
                ['default_carrier' => 'disabled']
            );
        }
        if (!in_array($idShop, $this->carriers->shops($idCarrier), true)) {
            throw new InvalidArgumentsException(
                sprintf('Carrier %d ("%s") is not offered on this shop.', $idCarrier, (string) $row['name']),
                null,
                ['default_carrier' => 'not_on_this_shop']
            );
        }

        return $idCarrier;
    }

    private static function text(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');

        return '' === $text ? '0' : $text;
    }
}
