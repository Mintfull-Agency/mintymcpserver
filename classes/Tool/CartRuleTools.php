<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Dto\CartRuleChanges;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\CartRuleService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

final class CartRuleTools implements ToolProviderInterface
{
    private const BOOL_FIELDS = [
        'active' => 'active',
        'partial_use' => 'partial_use',
        'highlight' => 'highlight',
        'free_shipping' => 'free_shipping',
        'minimum_amount_tax_incl' => 'minimum_amount_tax',
        'minimum_amount_shipping_included' => 'minimum_amount_shipping',
        'reduction_amount_tax_incl' => 'reduction_tax',
        'exclude_discounted_products' => 'reduction_exclude_special',
    ];

    private const LIMIT_HELP = 'A discount above the shop "Maximum discount (%)" is refused unless confirm_over_limit is true (ask the user '
        . 'first; the override is recorded in the audit log): reduction_percent is measured as is, reduction_amount (converted into the default '
        . 'currency) against the price of reduction_product (cheapest combination), or for the whole order against minimum_amount (same currency and tax basis), else '
        . 'against the average order of the shop over 90 days (no order: confirmation needed); gift_product is 100 %. In multistore, a rule '
        . 'on several shops gets the lowest limit of those shops.';

    public function __construct(
        private readonly CartRuleService $cartRules,
        private readonly LanguageResolver $languages,
    ) {
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'cart_rules_search',
                'Search cart rules',
                'Lists the cart rules (vouchers, discount codes) applying to this shop, newest first.',
                [
                    'query' => Schema::string('Text to look for in the name or the code.'),
                    'status' => Schema::enum(['all', 'current', 'expired', 'scheduled'], 'current: active, in its validity period and not exhausted.'),
                    'active' => Schema::boolean('Filter on the enabled flag.'),
                    'id_customer' => Schema::id('Only cart rules reserved to this customer.'),
                ] + Schema::pagination(),
                [],
                Capability::CART_RULES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->cartRules->search(
                    [
                        'query' => $args->string('query', null, 128),
                        'status' => (string) $args->enum('status', ['all', 'current', 'expired', 'scheduled'], 'all'),
                        'active' => $args->bool('active'),
                        'id_customer' => $args->int('id_customer', null, 1),
                    ],
                    $ctx->idShop,
                    $ctx->idLang,
                    $args->limit(),
                    $args->offset()
                )
            ),
            new ToolDefinition(
                'cart_rule_get',
                'Get a cart rule',
                'Returns a cart rule with its conditions, actions, translations and how many orders used it.',
                ['id_cart_rule' => Schema::id('Cart rule id.')],
                ['id_cart_rule'],
                Capability::CART_RULES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->cartRules->get(
                    $args->requireInt('id_cart_rule', 1),
                    $ctx->idShop,
                    $ctx->idLang
                )
            ),
            new ToolDefinition(
                'cart_rule_create',
                'Create a cart rule',
                'Creates a cart rule (voucher). It needs a name and at least one action: free_shipping, reduction_percent, '
                . 'reduction_amount or gift_product. Without code (or generate_code), the rule applies automatically to every eligible cart. '
                . 'Defaults follow the back office: valid from now for one month, usable once in total (quantity=1) and once per customer, enabled. '
                . 'For a public promo code, raise quantity (e.g. 1000). Country, carrier, group and product selection restrictions are managed in the back office. '
                . self::LIMIT_HELP,
                $this->properties(true) + [PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema()],
                ['name'],
                Capability::CART_RULES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->cartRules->create(
                    $this->changes($args, $ctx, true),
                    $ctx->idShop,
                    $ctx->idLang,
                    GuardedCall::of('cart_rule_create', $args, $ctx)
                ),
                readOnly: false,
                destructive: false,
                idempotent: false
            ),
            new ToolDefinition(
                'cart_rule_update',
                'Update a cart rule',
                'Updates only the fields passed. To end a promotion early, set active=false or date_to. ' . self::LIMIT_HELP,
                ['id_cart_rule' => Schema::id('Cart rule id.')] + $this->properties(false) + [PriceGuard::CONFIRM_ARGUMENT => PriceGuard::schema()],
                ['id_cart_rule'],
                Capability::CART_RULES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->cartRules->update(
                    $args->requireInt('id_cart_rule', 1),
                    $this->changes($args, $ctx, false),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->employee,
                    GuardedCall::of('cart_rule_update', $args, $ctx)
                ),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
            new ToolDefinition(
                'cart_rule_delete',
                'Delete a cart rule',
                'Deletes a cart rule. change_revert can usually recreate it with the same id and its conditions (its preview says when it cannot), but '
                . 'customers lose it meanwhile: prefer '
                . 'cart_rule_update with active=false to keep it. Runs as a dry run by default: show the user the cart rule it names, '
                . 'then call again with dry_run=false once they confirm.',
                [
                    'id_cart_rule' => Schema::id('Cart rule id.'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_TRUE, true),
                ],
                ['id_cart_rule'],
                Capability::CART_RULES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->cartRules->delete(
                    $args->requireInt('id_cart_rule', 1),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->employee,
                    (bool) $args->bool('dry_run', true)
                ),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function properties(bool $creation): array
    {
        return [
            'name' => Schema::translatable('Name displayed to customers (254 characters maximum).'),
            'description' => Schema::string('Internal description, not shown to customers.'),
            'code' => Schema::string('Code customers type at checkout. Empty string: automatic rule without code.'),
            'generate_code' => Schema::boolean('Generate a random unique code (ignored when code is given).'),
            'date_from' => Schema::dateTime($creation ? 'Start of validity. Defaults to now.' : 'Start of validity.'),
            'date_to' => Schema::dateTime($creation ? 'End of validity. Defaults to one month from now.' : 'End of validity.'),
            'quantity' => Schema::integer('Total number of times the rule can still be used.', 0),
            'quantity_per_user' => Schema::integer('Number of uses per customer.', 0),
            'priority' => Schema::integer('Order of application when several rules apply (1 first).', 1),
            'partial_use' => Schema::boolean('If the voucher is worth more than the cart, keep the remainder as a new voucher.'),
            'highlight' => Schema::boolean('Suggest the voucher in the cart when not used yet.'),
            'active' => Schema::boolean('Enable or disable the rule.'),
            'id_customer' => Schema::integer('Reserve the rule to this customer id (0 = everyone).', 0),
            'minimum_amount' => Schema::number('Minimum cart amount to use the rule.', 0),
            'minimum_amount_currency' => Schema::string('Currency ISO code of minimum_amount. Defaults to the shop currency.'),
            'minimum_amount_tax_incl' => Schema::boolean('minimum_amount includes taxes.'),
            'minimum_amount_shipping_included' => Schema::boolean('minimum_amount includes shipping.'),
            'free_shipping' => Schema::boolean('Offer shipping.'),
            'reduction_percent' => Schema::number('Percentage discount (0-100).', 0, 100),
            'reduction_amount' => Schema::number('Fixed amount discount.', 0),
            'reduction_currency' => Schema::string('Currency ISO code of reduction_amount. Defaults to the shop currency.'),
            'reduction_amount_tax_incl' => Schema::boolean('reduction_amount includes taxes (false: tax excluded).'),
            'reduction_product' => Schema::integer('What the discount applies to: 0 = whole order, -1 = cheapest product (percent only), or a product id.', -1),
            'exclude_discounted_products' => Schema::boolean('Do not apply the percentage on products already on sale.'),
            'gift_product' => Schema::integer('Product id offered with the cart (0 = none).', 0),
        ];
    }

    private function changes(Args $args, AuthContext $ctx, bool $creation): CartRuleChanges
    {
        $scalar = [];
        foreach (self::BOOL_FIELDS as $argument => $property) {
            if ($args->has($argument)) {
                $scalar[$property] = (bool) $args->bool($argument);
            }
        }

        if ($args->has('description')) {
            $scalar['description'] = (string) $args->string('description', null, 65000);
        }
        if ($args->has('code')) {
            $scalar['code'] = trim((string) $args->string('code', null, 254));
        }
        if ($args->has('date_from')) {
            $scalar['date_from'] = (string) $args->dateTime('date_from');
        }
        if ($args->has('date_to')) {
            $scalar['date_to'] = (string) $args->dateTime('date_to', true);
        }

        $integers = [
            'quantity' => [0, 10000000],
            'quantity_per_user' => [0, 10000000],
            'priority' => [1, 1000],
            'id_customer' => [0, PHP_INT_MAX],
            'reduction_product' => [-1, PHP_INT_MAX],
            'gift_product' => [0, PHP_INT_MAX],
        ];
        foreach ($integers as $argument => [$min, $max]) {
            if ($args->has($argument)) {
                $scalar[$argument] = (int) $args->int($argument, null, $min, $max);
            }
        }

        if ($args->has('minimum_amount')) {
            $scalar['minimum_amount'] = (float) $args->float('minimum_amount', null, 0, 1e9);
        }
        if ($args->has('reduction_percent')) {
            $scalar['reduction_percent'] = (float) $args->float('reduction_percent', null, 0, 100);
        }
        if ($args->has('reduction_amount')) {
            $scalar['reduction_amount'] = (float) $args->float('reduction_amount', null, 0, 1e9);
        }
        foreach (['minimum_amount_currency', 'reduction_currency'] as $argument) {
            if ($args->has($argument)) {
                $scalar[$argument] = $this->currencyId((string) $args->string($argument, null, 3), $argument, $ctx->idShop);
            }
        }

        $names = null;
        if ($args->has('name')) {
            $names = $this->languages->toLangValues(
                $args->raw('name'),
                'name',
                $ctx->idShop,
                (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $ctx->idShop),
                $creation,
                254
            );
        }

        $generateCode = (bool) $args->bool('generate_code', false) && '' === (string) ($scalar['code'] ?? '');

        return new CartRuleChanges($scalar, $names, $generateCode);
    }

    private function currencyId(string $isoCode, string $argument, int $idShop): int
    {
        $id = (int) \Currency::getIdByIsoCode(strtoupper($isoCode), $idShop);
        if ($id <= 0) {
            throw new InvalidArgumentsException(sprintf('Argument "%s": unknown currency %s in this shop.', $argument, $isoCode));
        }

        return $id;
    }
}
