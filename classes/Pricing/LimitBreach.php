<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

/**
 * One write above a business limit of the shop: a discount larger than "Maximum discount", or a
 * product or combination price moved by more than "Maximum price change". A discount that cannot
 * be measured but may be large (an amount without any price to compare it with) is a breach too:
 * its value is null and $reason says why it was not measured.
 */
final class LimitBreach
{
    public const DISCOUNT = 'max_discount';
    public const PRICE_CHANGE = 'max_price_change';

    /**
     * @param string $limitName self::DISCOUNT or self::PRICE_CHANGE
     * @param string $subject what the write is on, e.g. "product #3"
     * @param float|null $value the discount or the price change, in percent; null when it cannot be measured
     * @param int $limit the limit of the shop, in percent (never 0: 0 means no limit, so no breach)
     * @param float|null $before former price tax excluded (price changes only)
     * @param float|null $after new price tax excluded (price changes only)
     * @param string|null $reason why the value could not be measured (only when $value is null)
     */
    public function __construct(
        public readonly string $limitName,
        public readonly string $subject,
        public readonly ?float $value,
        public readonly int $limit,
        public readonly ?float $before = null,
        public readonly ?float $after = null,
        public readonly ?string $reason = null,
    ) {
    }

    /**
     * The name of the setting as the Settings screen shows it.
     */
    public function settingLabel(): string
    {
        return self::DISCOUNT === $this->limitName ? 'Maximum discount (%)' : 'Maximum price change (%)';
    }

    public function describe(): string
    {
        if (null === $this->value) {
            return sprintf(
                'The discount on %s cannot be measured against the limit of %d %% (setting "%s"): %s It needs confirm_over_limit.',
                $this->subject,
                $this->limit,
                $this->settingLabel(),
                rtrim((string) $this->reason, '.') . '.'
            );
        }
        if (self::DISCOUNT === $this->limitName) {
            return sprintf(
                'The discount of %s %% on %s is above the limit of %d %% (setting "%s").',
                self::percent($this->value),
                $this->subject,
                $this->limit,
                $this->settingLabel()
            );
        }

        return sprintf(
            'The price of %s would change by %s %% (%s to %s tax excluded), above the limit of %d %% (setting "%s").',
            $this->subject,
            self::percent($this->value),
            self::amount($this->before),
            self::amount($this->after),
            $this->limit,
            $this->settingLabel()
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $array = [
            'subject' => $this->subject,
            'limit' => $this->limitName,
            'setting' => $this->settingLabel(),
            'value_percent' => null === $this->value ? null : round($this->value, 2),
            'limit_percent' => $this->limit,
        ];
        if (null === $this->value) {
            $array['not_measured'] = (string) $this->reason;
        }
        if (null !== $this->before && null !== $this->after) {
            $array['price_before_tax_excl'] = round($this->before, 6);
            $array['price_after_tax_excl'] = round($this->after, 6);
        }

        return $array;
    }

    private static function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function amount(?float $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
