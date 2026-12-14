<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleInput;
use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleParser;
use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleRepository;
use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleService;
use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\LimitBreach;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\TaxRateResolver;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Catalog price rules (Catalog > Discounts > Catalog price rules): discounts applied to the
 * products their conditions pick, before the cart. Vouchers are the cart_rule_* tools.
 */
final class PriceRuleTools implements ToolProviderInterface
{
    private const HINT = 'Find the rule with price_rules_list.';

    /**
     * Above this many products, applying the rule (one specific price written per product, or per
     * combination with an attribute condition, during the call) may run past the PHP time limit.
     */
    public const LARGE_APPLY = 5000;
    private const LIMIT_HELP = 'A discount above the shop "Maximum discount (%)" is refused unless confirm_over_limit is true (the dry run '
        . 'reports it in over_limit; ask the user before confirming): a percentage as is, a fixed price against the highest price of the products '
        . 'picked (0 = 100 %), an amount against their lowest price (tax included: brought to tax excluded with their lowest tax rate); with nothing to compare (no priced product picked) confirmation is '
        . 'needed too. A rule for every shop gets the lowest limit of the shops.';
    /**
     * Arguments of price_rule_update the measure depends on: when one is given, the merged rule is
     * measured again (the products it picks and its currency change what an amount or a fixed price
     * takes off).
     */
    private const DISCOUNT_ARGUMENTS = ['reduction_type', 'reduction', 'reduction_tax', 'price', 'currency', 'conditions'];
    private const CONDITIONS_HELP = 'conditions is a list of groups, each a list of {"type": category|manufacturer|supplier|attribute|feature, "id": ...}: '
        . 'all the conditions of a group must hold, one group is enough; no group = every product. An attribute condition picks combinations.';

    public function __construct(
        private readonly PriceRuleRepository $rules,
        private readonly PriceRuleParser $parser,
        private readonly PriceRuleService $service,
        private readonly ShopScope $scope,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
        private readonly PriceGuard $guard,
        private readonly TaxRateResolver $taxRates,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $rules = new PriceRuleRepository($db);

        return new self(
            $rules,
            new PriceRuleParser($rules),
            new PriceRuleService(),
            new ShopScope(new ShopLinks($db)),
            new LanguageResolver(),
            $logger,
            PriceGuard::create($db, $logger),
            new TaxRateResolver()
        );
    }

    public function getTools(): array
    {
        $dryRun = Schema::boolean('true (default): report what would be written and how many products it picks, nothing is saved.');

        return [
            new ToolDefinition(
                'price_rules_list',
                'Price rules: list',
                'Catalog price rules of this shop and of all shops (id_shop 0): reduction, currency, country, group, quantity, dates and conditions.',
                [
                    'query' => Schema::string('Filter on the name.'),
                    'current' => Schema::boolean('Only the rules running now.'),
                    'language' => Schema::language(),
                ] + Schema::pagination(20, 100),
                [],
                Capability::PRICE_RULES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listRules($args, $ctx)
            ),
            new ToolDefinition(
                'price_rule_get',
                'Price rules: read one',
                'A catalog price rule with its conditions (names in the language asked) and the number of products it gives a price to now.',
                ['price_rule_id' => Schema::id('Rule id (see price_rules_list).'), 'language' => Schema::language()],
                ['price_rule_id'],
                Capability::PRICE_RULES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getRule($args, $ctx)
            ),
            new ToolDefinition(
                'price_rule_create',
                'Price rules: create',
                'Create a catalog price rule on this shop and apply it to the products its conditions pick. ' . self::CONDITIONS_HELP
                . ' Always run it first with dry_run true, tell the user the reduction, the dates and how many products it picks, and wait for their go. '
                . self::LIMIT_HELP,
                $this->ruleProperties(false) + ['dry_run' => $dryRun, PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema()],
                ['name'],
                Capability::PRICE_RULES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createRule($args, $ctx),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'price_rule_update',
                'Price rules: edit',
                'Change a catalog price rule (only the fields given; conditions, when given, replace all the former ones) and apply it again. '
                . self::CONDITIONS_HELP . ' Always run it first with dry_run true and wait for the user\'s go. A rule of all shops (id_shop 0) needs all_shops. '
                . self::LIMIT_HELP,
                ['price_rule_id' => Schema::id('Rule id.')] + $this->ruleProperties(true) + [
                    'dry_run' => $dryRun,
                    'all_shops' => Schema::boolean('Allow the change of a rule of all shops (ask the user first).'),
                    PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema(),
                ],
                ['price_rule_id'],
                Capability::PRICE_RULES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateRule($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'price_rule_delete',
                'Price rules: delete',
                'Delete a catalog price rule and the prices it gave to products. Always run it first with dry_run true, tell the user how many '
                . 'products lose the reduction, and wait for their go. Cannot be undone: the dry run returns the rule to recreate it. '
                . 'A rule of all shops (id_shop 0) needs all_shops.',
                [
                    'price_rule_id' => Schema::id('Rule id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.'),
                    'all_shops' => Schema::boolean('Allow the deletion of a rule of all shops (ask the user first).'),
                ],
                ['price_rule_id'],
                Capability::PRICE_RULES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->deleteRule($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listRules(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->idLang($args, $ctx);
        $query = $args->string('query', null, 128);
        $current = (bool) $args->bool('current', false);
        $rules = $this->rules->rules($ctx->idShop, $query, $current, $args->limit(20, 100), $args->offset());

        return [
            'price_rules' => $this->withConditions($rules, $idLang),
            'total' => $this->rules->rulesCount($ctx->idShop, $query, $current),
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getRule(Args $args, AuthContext $ctx): array
    {
        $idRule = $args->requireInt('price_rule_id', 1);
        $idLang = $this->idLang($args, $ctx);
        $rule = $this->load($idRule, $ctx);

        return [
            'price_rule' => $this->withConditions([$rule], $idLang)[0],
            'products_with_its_price' => $this->rules->productsApplied($idRule, $ctx->idShop),
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createRule(Args $args, AuthContext $ctx): array
    {
        $dryRun = (bool) $args->bool('dry_run', true);
        $input = $this->parser->parse($args, $ctx->idShop, null);
        $estimate = $this->rules->productsMatching($input->conditionGroups, $ctx->idShop);
        $call = GuardedCall::of('price_rule_create', $args, $ctx);
        $breaches = $this->overLimit($input, $ctx);
        $report = ['rule' => $input->toArray(), 'products_matching_estimate' => $estimate, 'dry_run' => $dryRun]
            + self::applyWarnings($estimate, $input) + PriceGuard::report($breaches, $call->confirmed);
        if ($dryRun) {
            return $report + ([] !== $breaches && !$call->confirmed ? ['would_be_refused' => true] : []);
        }
        $this->guard->enforce($breaches, $call);
        $idRule = $this->service->create($input);
        $this->log(sprintf('Catalog price rule %d "%s" created', $idRule, $input->name), $ctx, $idRule);

        return ['created' => true, 'id_specific_price_rule' => $idRule, 'products_with_its_price' => $this->rules->productsApplied($idRule, $ctx->idShop)] + $report;
    }

    /**
     * @return array<string, mixed>
     */
    private function updateRule(Args $args, AuthContext $ctx): array
    {
        $idRule = $args->requireInt('price_rule_id', 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $current = $this->load($idRule, $ctx);
        $this->guardAllShops($current, $ctx, (bool) $args->bool('all_shops', false), 'changing it');
        $conditions = $this->rules->conditions([$idRule])[$idRule] ?? [];
        $input = $this->parser->parse($args, $ctx->idShop, $current, $conditions);
        $estimate = $this->rules->productsMatching($input->conditionGroups, $ctx->idShop);
        $report = [
            'previous' => $current + ['conditions' => $conditions],
            'rule' => $input->toArray(),
            'products_matching_estimate' => $estimate,
            'dry_run' => $dryRun,
        ] + self::applyWarnings($estimate, $input);
        $call = GuardedCall::of('price_rule_update', $args, $ctx);
        // Only a change of the reduction itself is measured again: moving the dates of a rule confirmed above the limit is not refused.
        $breaches = [] === array_intersect(self::DISCOUNT_ARGUMENTS, array_keys($args->all())) ? [] : $this->overLimit($input, $ctx, $idRule);
        $report += PriceGuard::report($breaches, $call->confirmed);
        if ($dryRun) {
            return $report + ([] !== $breaches && !$call->confirmed ? ['would_be_refused' => true] : []);
        }
        $this->guard->enforce($breaches, $call);
        $this->service->update($idRule, $input, $args->has('conditions'));
        $this->log(sprintf('Catalog price rule %d updated', $idRule), $ctx, $idRule);

        return ['updated' => true, 'products_with_its_price' => $this->rules->productsApplied($idRule, $ctx->idShop)] + $report;
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteRule(Args $args, AuthContext $ctx): array
    {
        $idRule = $args->requireInt('price_rule_id', 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $rule = $this->load($idRule, $ctx);
        $this->guardAllShops($rule, $ctx, (bool) $args->bool('all_shops', false), 'deleting it');
        $report = [
            'price_rule' => $rule + ['conditions' => $this->rules->conditions([$idRule])[$idRule] ?? []],
            'products_losing_its_price' => $this->rules->productsApplied($idRule, $ctx->idShop),
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report;
        }
        $this->service->delete($idRule);
        $this->log(sprintf('Catalog price rule %d "%s" deleted', $idRule, (string) $rule['name']), $ctx, $idRule);

        return $report + ['deleted' => true];
    }

    /**
     * The discount of the rule against "Maximum discount (%)" of the shops it applies to (every shop:
     * the lowest limit among them). A percentage is measured as is, with or without a fixed price. A
     * fixed price is compared with the highest regular price (product_shop, tax excluded) of the
     * products the rule picks on the shop of the call, where it takes the most off, and a fixed price
     * of 0 is 100 %. An amount is compared with their lowest price, where it weighs the most (100 % when
     * it reaches it); an amount tax included is first brought to tax excluded with the lowest tax rate
     * of those products, the safe side (the largest amount tax excluded). Prices are converted into the
     * currency of the rule. When nothing can be compared
     * (no product picked has a price, a currency without a rate) the discount needs confirm_over_limit.
     *
     * @return list<LimitBreach>
     */
    private function overLimit(PriceRuleInput $input, AuthContext $ctx, ?int $idRule = null): array
    {
        $shops = $input->idShop > 0 ? $input->idShop : PriceGuard::ALL_SHOPS;
        $subject = null === $idRule ? 'the new catalog price rule' : sprintf('catalog price rule #%d', $idRule);
        $fixed = $input->price >= 0;
        $percentage = 'percentage' === $input->reductionType;
        $values = [];
        if ($percentage && $input->reduction > 0) {
            $values[] = $input->reduction;
        }
        if ($fixed && $input->price <= 0) {
            $values[] = 100.0;
        } elseif ($fixed || (!$percentage && $input->reduction > 0)) {
            $rate = $this->rules->conversionRate($input->idCurrency, $ctx->idShop);
            $range = null === $rate ? null : $this->rules->priceRange($input->conditionGroups, $ctx->idShop);
            if (null === $rate || null === $range) {
                $breach = $this->guard->unmeasured(
                    $shops,
                    $subject,
                    null === $rate ? 'the currency of the rule has no conversion rate on this shop' : 'no product the rule picks has a price to compare it with'
                );

                return null === $breach ? [] : [$breach];
            }
            $regular = ($fixed ? $range['max'] : $range['min']) * $rate;
            $base = $fixed ? $input->price : $regular;
            $amount = $input->reduction;
            if (!$percentage && $input->reductionTax) {
                $amount /= 1 + $this->lowestTaxRate($range['tax_rules_groups'], $ctx->idShop) / 100;
            }
            $final = $percentage ? $base * (1 - $input->reduction / 100) : max(0.0, $base - $amount);
            $values[] = PriceGuard::percentOff($regular, $final) ?? 0.0;
        }
        if ([] === $values) {
            return [];
        }
        $breach = $this->guard->discount($shops, $subject, max($values));

        return null === $breach ? [] : [$breach];
    }

    /**
     * Lowest rate, in the shop default country, of these tax rules groups; 0 without any.
     *
     * @param list<int> $groups
     */
    private function lowestTaxRate(array $groups, int $idShop): float
    {
        $rates = array_map(fn (int $group): float => $this->taxRates->rateForGroup($group, $idShop), $groups);

        return [] === $rates ? 0.0 : max(0.0, min($rates));
    }

    /**
     * A rule with conditions is applied product by product while the call runs, as the back office does:
     * on a large selection the user must know it can stop half way (the server time limit).
     *
     * @return array{warnings?: list<string>}
     */
    private static function applyWarnings(int $estimate, PriceRuleInput $input): array
    {
        if ([] === $input->conditionGroups || $estimate <= self::LARGE_APPLY) {
            return [];
        }

        return ['warnings' => [sprintf(
            'The rule picks about %d products: applying it writes one specific price per product (per combination with an attribute condition) '
            . 'during the call, which may run past the server time limit and leave it partly applied. Tell the user; narrower conditions, '
            . 'or saving the rule from the back office, are safer.',
            $estimate
        )]];
    }

    /**
     * @return array<string, mixed>
     */
    private function load(int $idRule, AuthContext $ctx): array
    {
        $rule = $this->rules->rule($idRule);
        if (null === $rule || !in_array($rule['id_shop'], [0, $ctx->idShop], true)) {
            throw new NotFoundException(sprintf('No catalog price rule #%d on this shop.', $idRule), self::HINT);
        }

        return $rule;
    }

    /**
     * A rule of id_shop 0 applies on every shop: its change needs all_shops and an account that manages them all.
     *
     * @param array<string, mixed> $rule
     */
    private function guardAllShops(array $rule, AuthContext $ctx, bool $allShops, string $what): void
    {
        if (0 !== $rule['id_shop']) {
            return;
        }
        $this->scope->creationShops($ctx, true, 'catalog price rule');
        if (!$allShops) {
            throw new ConflictException(
                sprintf('The catalog price rule #%d applies on every shop: %s changes it there too. Tell the user, then call again with all_shops true if they agree.', $rule['id_specific_price_rule'], $what),
                'Wait for the user\'s go before calling again with all_shops true.'
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $rules
     *
     * @return list<array<string, mixed>>
     */
    private function withConditions(array $rules, int $idLang): array
    {
        $conditions = $this->rules->conditions(array_map(static fn (array $rule): int => (int) $rule['id_specific_price_rule'], $rules));
        foreach ($rules as $i => $rule) {
            $rules[$i]['conditions'] = array_map(
                fn (array $group): array => array_map(
                    fn (array $condition): array => $condition + ['name' => $this->rules->conditionName($condition['type'], $condition['id'], $idLang)],
                    $group
                ),
                $conditions[(int) $rule['id_specific_price_rule']] ?? []
            );
        }

        return $rules;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function ruleProperties(bool $update): array
    {
        $keep = $update ? ' Kept when omitted.' : '';

        return [
            'name' => Schema::string('Name (internal), 255 characters at most.'),
            'currency' => Schema::string('Currency ISO code, e.g. "EUR"; "" or omitted = every currency.' . $keep),
            'country' => Schema::string('Country ISO code, e.g. "FR"; "" or omitted = every country.' . $keep),
            'group_id' => Schema::integer('Customer group (see customer_groups_list); 0 or omitted = every group.' . $keep, 0),
            'from_quantity' => Schema::integer('Minimum quantity (default 1).' . $keep, 1),
            'price' => Schema::number('Fixed price tax excluded, or -1 (default) to keep the product price.' . $keep, -1),
            'reduction_type' => Schema::enum(['amount', 'percentage'], 'amount (default) or percentage.' . $keep),
            'reduction' => Schema::number('Amount, or percentage as shown in the back office (10 = 10 %).' . $keep, 0),
            'reduction_tax' => Schema::boolean('An amount is tax included (true, default) or excluded.' . $keep),
            'date_from' => Schema::dateTime('Start; "" = no start.' . $keep),
            'date_to' => Schema::dateTime('End; "" = no end.' . $keep),
            'conditions' => [
                'type' => 'array',
                'maxItems' => PriceRuleParser::MAX_GROUPS,
                'description' => 'Groups of conditions (OR between groups, AND inside a group); [] = every product.' . ($update ? ' Replaces the former ones when given.' : ''),
                'items' => [
                    'type' => 'array',
                    'maxItems' => PriceRuleParser::MAX_CONDITIONS,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => Schema::enum(PriceRuleRepository::CONDITION_TYPES, 'What the condition is on.'),
                            'id' => Schema::id('Id of the category, brand, supplier, attribute value or feature value.'),
                        ],
                        'required' => ['type', 'id'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
        ];
    }

    private function idLang(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
    }

    private function log(string $message, AuthContext $ctx, int $idRule): void
    {
        $this->logger->info($message, ['id_shop' => $ctx->idShop, 'id_employee' => (int) $ctx->employee->id, 'id_specific_price_rule' => $idRule]);
    }
}
