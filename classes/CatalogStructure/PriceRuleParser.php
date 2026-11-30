<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Turns the arguments of price_rule_create / price_rule_update into a checked PriceRuleInput,
 * with the checks of the back office form, before anything is written.
 */
class PriceRuleParser
{
    public const MAX_GROUPS = 20;
    public const MAX_CONDITIONS = 20;
    private const CONDITION_WORDS = [
        'category' => 'category (categories_list)',
        'manufacturer' => 'brand (manufacturers_list)',
        'supplier' => 'supplier (suppliers_list)',
        'attribute' => 'attribute value (attribute_group_get)',
        'feature' => 'feature value (feature_get)',
    ];

    public function __construct(private readonly PriceRuleRepository $rules)
    {
    }

    /**
     * @param array<string, mixed>|null $current the rule as PriceRuleRepository::rule() reads it, for an update
     * @param list<list<array{type: string, id: int}>> $currentConditions
     */
    public function parse(Args $args, int $idShop, ?array $current, array $currentConditions = []): PriceRuleInput
    {
        $name = null === $current ? $args->requireString('name', 255) : (string) $args->string('name', (string) $current['name'], 255);
        $name = trim($name);
        // The core rule (isCleanHtml) runs again on save; tags are refused here already.
        if ('' === $name || $name !== strip_tags($name)) {
            throw new InvalidArgumentsException('name must be a plain text of 1 to 255 characters.', null, ['name' => 'invalid']);
        }
        $idCurrency = $this->currency($args, $idShop, $current);
        $idCountry = $this->country($args, $current);
        $idGroup = (int) $args->int('group_id', (int) ($current['id_group'] ?? 0), 0);
        if ($idGroup > 0 && (null === $current || $args->has('group_id')) && !$this->rules->groupOnShop($idGroup, $idShop)) {
            throw new InvalidArgumentsException(sprintf('No customer group #%d on this shop.', $idGroup), 'Find it with customer_groups_list; 0 means every group.', ['group_id' => 'unknown']);
        }
        $fromQuantity = (int) $args->int('from_quantity', (int) ($current['from_quantity'] ?? 1), 1, 1000000);
        $price = (float) $args->float('price', (float) ($current['price'] ?? -1), -1);
        if ($price < 0 && -1.0 !== $price) {
            throw new InvalidArgumentsException('price is a fixed price tax excluded, or -1 to keep the price of the product.', null, ['price' => 'invalid']);
        }
        $type = (string) $args->enum('reduction_type', ['amount', 'percentage'], (string) ($current['reduction_type'] ?? 'amount'));
        $reduction = (float) $args->float('reduction', isset($current['reduction']) ? (float) $current['reduction'] : null, 0);
        if ('percentage' === $type && $reduction > 100) {
            throw new InvalidArgumentsException('A percentage reduction is at most 100 (10 = 10 %).', null, ['reduction' => 'above 100']);
        }
        if (-1.0 === $price && $reduction <= 0) {
            throw new InvalidArgumentsException('The rule would change nothing: give a reduction, or a fixed price.', null, ['reduction' => 'required']);
        }
        $reductionTax = (bool) $args->bool('reduction_tax', (bool) ($current['reduction_tax'] ?? true));
        $from = $this->date($args, 'date_from', false, $current);
        $to = $this->date($args, 'date_to', true, $current);
        if ('' !== $from && '' !== $to && $to < $from) {
            throw new InvalidArgumentsException('date_to is before date_from.', null, ['date_to' => 'before date_from']);
        }
        $conditions = $args->has('conditions') ? $this->conditions($args->raw('conditions'), $idShop) : $currentConditions;

        return new PriceRuleInput(
            $name,
            null === $current ? $idShop : (int) $current['id_shop'],
            $idCurrency,
            $idCountry,
            $idGroup,
            $fromQuantity,
            $price,
            $type,
            $reduction,
            $reductionTax,
            $from,
            $to,
            $conditions
        );
    }

    /**
     * @return list<list<array{type: string, id: int}>>
     */
    public function conditions(mixed $raw, int $idShop): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentsException('conditions must be a list of groups, each a list of {"type", "id"}.', null, ['conditions' => 'list expected']);
        }
        if (count($raw) > self::MAX_GROUPS) {
            throw new InvalidArgumentsException(sprintf('At most %d condition groups.', self::MAX_GROUPS), null, ['conditions' => 'too many groups']);
        }
        $groups = [];
        foreach ($raw as $g => $group) {
            if (!is_array($group) || !array_is_list($group) || [] === $group || count($group) > self::MAX_CONDITIONS) {
                throw new InvalidArgumentsException(
                    sprintf('conditions[%d] must be a list of 1 to %d conditions.', $g, self::MAX_CONDITIONS),
                    null,
                    [sprintf('conditions[%d]', $g) => 'invalid group']
                );
            }
            $conditions = [];
            foreach ($group as $c => $condition) {
                $path = sprintf('conditions[%d][%d]', $g, $c);
                $type = is_array($condition) ? ($condition['type'] ?? null) : null;
                $id = is_array($condition) ? ($condition['id'] ?? null) : null;
                if (is_string($id) && ctype_digit($id)) {
                    $id = (int) $id;
                }
                if (!is_string($type) || !isset(self::CONDITION_WORDS[$type])) {
                    throw new InvalidArgumentsException(
                        sprintf('%s.type must be one of: %s.', $path, implode(', ', PriceRuleRepository::CONDITION_TYPES)),
                        null,
                        [$path => 'unknown type']
                    );
                }
                if (!is_int($id) || $id <= 0 || !$this->rules->conditionTargetExists($type, $id, $idShop)) {
                    throw new InvalidArgumentsException(
                        sprintf('%s: no %s of this shop has the id %s.', $path, explode(' (', self::CONDITION_WORDS[$type])[0], is_scalar($id) ? (string) $id : '?'),
                        sprintf('Find it with %s.', rtrim(explode(' (', self::CONDITION_WORDS[$type])[1], ')')),
                        [$path => 'unknown id']
                    );
                }
                $conditions[] = ['type' => $type, 'id' => $id];
            }
            $groups[] = $conditions;
        }

        return $groups;
    }

    /**
     * @param array<string, mixed>|null $current
     */
    private function currency(Args $args, int $idShop, ?array $current): int
    {
        if (!$args->has('currency')) {
            // Kept as is: resolving the code again would turn a currency the shop no longer has into "every currency".
            if (isset($current['id_currency'])) {
                return (int) $current['id_currency'];
            }

            return null === ($current['currency'] ?? null) ? 0 : (int) $this->rules->currencyId((string) $current['currency'], $idShop);
        }
        $iso = trim((string) $args->string('currency', null, 3));
        if ('' === $iso) {
            return 0;
        }
        $id = $this->rules->currencyId($iso, $idShop);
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
            if (isset($current['id_country'])) {
                return (int) $current['id_country'];
            }

            return null === ($current['country'] ?? null) ? 0 : (int) $this->rules->countryId((string) $current['country']);
        }
        $iso = trim((string) $args->string('country', null, 3));
        if ('' === $iso) {
            return 0;
        }
        $id = $this->rules->countryId($iso);
        if (null === $id) {
            throw new InvalidArgumentsException(sprintf('Unknown country "%s".', $iso), 'Give an ISO code such as "FR", or "" for every country.', ['country' => 'unknown']);
        }

        return $id;
    }

    /**
     * A date or date-time, "" for no limit (an empty string clears it on an update).
     *
     * @param array<string, mixed>|null $current
     */
    private function date(Args $args, string $key, bool $endOfDay, ?array $current): string
    {
        if (!$args->has($key)) {
            return (string) ($current[$key] ?? '');
        }
        if ('' === trim((string) $args->string($key))) {
            return '';
        }

        return (string) $args->dateTime($key, $endOfDay);
    }
}
