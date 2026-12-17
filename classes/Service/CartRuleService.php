<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Dto\CartRuleChanges;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\LimitBreach;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Pricing\PriceReader;
use Mintfull\MintyMcpServer\Repository\CartRuleRepository;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Support\Money;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Cart rules (vouchers) through PrestaShop's CartRule ObjectModel.
 *
 * Multistore: a rule created from a shop is restricted to that shop. A rule can only be
 * changed or deleted when the employee manages every shop it applies to.
 */
class CartRuleService
{
    /** Fields whose change makes the discount of a rule measured again on update. */
    private const DISCOUNT_FIELDS = [
        'reduction_percent', 'reduction_amount', 'reduction_product', 'reduction_currency', 'reduction_tax',
        'minimum_amount', 'minimum_amount_currency', 'minimum_amount_tax', 'gift_product',
    ];
    /** Days of orders the average order value covers: what an amount on the whole order without a minimum is compared with. */
    public const AVERAGE_ORDER_DAYS = 90;

    /** @var array<int, float|null> average order value by shop, read once per call */
    private array $averageOrderValues = [];

    public function __construct(
        private readonly CartRuleRepository $cartRules,
        private readonly CatalogRepository $catalog,
        private readonly LanguageResolver $languages,
        private readonly CustomerRepository $customers,
        private readonly PriceGuard $priceGuard,
        private readonly PriceReader $prices,
    ) {
    }

    /**
     * @param array{query?: ?string, status?: string, active?: ?bool, id_customer?: ?int} $filters
     *
     * @return array<string, mixed>
     */
    public function search(array $filters, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $result = $this->cartRules->search($filters, $idShop, $idLang, $limit, $offset);

        return [
            'total' => $result['total'],
            'limit' => $limit,
            'offset' => $offset,
            'cart_rules' => array_map(fn (array $row): array => $this->present($row), $result['rows']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $idCartRule, int $idShop, int $idLang): array
    {
        $rule = $this->load($idCartRule, $idShop);
        $row = $this->cartRules->findRow($idCartRule, $idLang);
        if (null === $row) {
            throw new NotFoundException(sprintf('Cart rule #%d does not exist.', $idCartRule));
        }

        $translations = [];
        foreach ($this->languages->languages($idShop) as $language) {
            $translations[$language['iso_code']] = (string) ($rule->name[$language['id_lang']] ?? '');
        }

        return $this->present($row) + [
            'translations' => $translations,
            'times_used_in_orders' => $this->cartRules->usageCount($idCartRule, $idShop),
            'restricted_to_shops' => (bool) $rule->shop_restriction ? $this->cartRules->restrictedShopIds($idCartRule) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function create(CartRuleChanges $changes, int $idShop, int $idLang, ?GuardedCall $call = null): array
    {
        if (null === $changes->names) {
            throw new InvalidArgumentsException('Argument "name" is required.');
        }

        $defaultCurrency = (int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop);
        $rule = new \CartRule();
        $rule->date_from = date('Y-m-d H:i:s');
        $rule->date_to = date('Y-m-d 23:59:59', (int) strtotime('+1 month'));
        $rule->quantity = 1;
        $rule->quantity_per_user = 1;
        $rule->priority = 1;
        $rule->partial_use = true;
        $rule->highlight = false;
        $rule->active = true;
        $rule->code = '';
        $rule->minimum_amount = 0;
        $rule->minimum_amount_tax = false;
        $rule->minimum_amount_shipping = false;
        $rule->minimum_amount_currency = $defaultCurrency;
        $rule->reduction_currency = $defaultCurrency;
        $rule->reduction_tax = false;
        $rule->reduction_percent = 0;
        $rule->reduction_amount = 0;
        $rule->reduction_product = 0;
        $rule->free_shipping = false;
        $rule->gift_product = 0;
        $rule->id_customer = 0;

        $this->apply($rule, $changes, $idShop, null);

        $multistore = \Shop::isFeatureActive();
        $rule->shop_restriction = $multistore;

        $this->validate($rule, $idShop, null);
        // Restricted to this shop in multistore, the only shop otherwise.
        $breaches = $this->refuseUnconfirmed($rule, $idShop, 'the new cart rule', $call, $idShop);

        if (!$rule->add()) {
            throw new ToolException('PrestaShop could not save the new cart rule (database error).', 'Nothing was created. Retry in a moment; if it fails again, the administrator will find the error in Advanced Parameters > Logs.');
        }

        if ($multistore && !$this->cartRules->restrictToShop((int) $rule->id, $idShop)) {
            // A restricted rule without its shop link would apply nowhere and be unmanageable: roll it back.
            $rule->delete();
            throw new ToolException('PrestaShop refused to attach the cart rule to this shop; nothing was created.');
        }
        if ([] !== $breaches && null !== $call) {
            // Recorded once the rule really exists; an override that cannot be traced is rolled back.
            try {
                $this->priceGuard->recordOverride($breaches, $call);
            } catch (ToolException $e) {
                $rule->delete();
                throw $e;
            }
        }

        return $this->get((int) $rule->id, $idShop, $idLang) + PriceGuard::report($breaches, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function update(int $idCartRule, CartRuleChanges $changes, int $idShop, int $idLang, \Employee $employee, ?GuardedCall $call = null): array
    {
        if ($changes->isEmpty()) {
            throw new InvalidArgumentsException('Nothing to update: pass at least one field to change.');
        }

        $rule = $this->load($idCartRule, $idShop);
        $this->assertManageable($rule, $employee);
        $this->apply($rule, $changes, $idShop, $idCartRule);
        $this->validate($rule, $idShop, $idCartRule);
        // Only a change of the discount is measured again: ending a rule confirmed above the limit is never refused.
        $breaches = [] === array_intersect(self::DISCOUNT_FIELDS, array_keys($changes->scalarFields))
            ? []
            : $this->refuseUnconfirmed($rule, $idShop, sprintf('cart rule #%d', $idCartRule), $call, $this->shopsOf($rule, $idCartRule, $idShop));
        if ([] !== $breaches && null !== $call) {
            // Every check has passed: the override is recorded right before the write, as product_update does.
            $this->priceGuard->recordOverride($breaches, $call);
        }

        if (!$rule->update()) {
            throw new ToolException('PrestaShop could not save the cart rule changes (database error).', 'The cart rule was not changed. Retry in a moment.');
        }

        return $this->get($idCartRule, $idShop, $idLang) + PriceGuard::report($breaches, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(int $idCartRule, int $idShop, int $idLang, \Employee $employee, bool $dryRun = false): array
    {
        $rule = $this->load($idCartRule, $idShop);
        $this->assertManageable($rule, $employee);
        $name = (string) ($rule->name[$idLang] ?? '');
        $code = (string) $rule->code;

        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_cart_rule' => $idCartRule,
                'name' => $name,
                'code' => $code,
                'active' => (bool) $rule->active,
                'note' => 'Orders that already used this cart rule would keep their discount. Prefer cart_rule_update with active=false to stop it. '
                    . 'Nothing was deleted. ' . DryRun::USUALLY_REVERTIBLE,
            ];
        }

        if (!$rule->delete()) {
            throw new ToolException('PrestaShop refused to delete the cart rule.', 'Disable it instead (cart_rule_update with active=false).');
        }

        return [
            'deleted' => true,
            'id_cart_rule' => $idCartRule,
            'name' => $name,
            'code' => $code,
            'note' => 'Orders that already used this cart rule keep their discount.',
        ];
    }

    /**
     * Refuses, before any write, a discount above "Maximum discount (%)" of the shops the rule applies
     * to unless the call confirmed it. The override itself is recorded by the caller once the write is
     * certain to happen.
     *
     * @param int|list<int> $shops
     *
     * @return list<LimitBreach> the breaches confirmed, [] when the rule is within the limit
     */
    private function refuseUnconfirmed(\CartRule $rule, int $idShop, string $subject, ?GuardedCall $call, int|array $shops): array
    {
        $breaches = $this->discountBreaches($rule, $idShop, $subject, $shops);
        if ([] !== $breaches && (null === $call || !$call->confirmed)) {
            throw PriceGuard::refusal($breaches);
        }

        return $breaches;
    }

    /**
     * The shops a rule being changed applies to: those it is restricted to, or every shop.
     *
     * @return int|list<int>
     */
    private function shopsOf(\CartRule $rule, int $idCartRule, int $idShop): int|array
    {
        if ($rule->shop_restriction) {
            $shops = $this->cartRules->restrictedShopIds($idCartRule);

            return [] === $shops ? $idShop : $shops;
        }

        return \Shop::isFeatureActive() ? PriceGuard::ALL_SHOPS : $idShop;
    }

    /**
     * The discounts of a rule against the limit: reduction_percent as is; reduction_amount (converted
     * into the default currency) against the regular price of reduction_product (its cheapest combination), or for the whole order
     * against minimum_amount (same currency and tax basis) and otherwise against the average order value
     * of the shop over the last AVERAGE_ORDER_DAYS days, 100 % at most; gift_product is 100 % of that
     * product. An amount that cannot be compared with anything needs confirm_over_limit.
     *
     * @param int|list<int> $shops
     *
     * @return list<LimitBreach>
     */
    private function discountBreaches(\CartRule $rule, int $idShop, string $subject, int|array $shops): array
    {
        $found = [];
        $percent = (float) $rule->reduction_percent;
        if ($percent > 0) {
            $found[] = $this->priceGuard->discount($shops, $subject, $percent);
        }
        $amount = (float) $rule->reduction_amount;
        if ($amount > 0) {
            $found[] = $this->amountBreach($rule, $amount, $idShop, $subject, $shops);
        }
        $gift = (int) $rule->gift_product;
        if ($gift > 0 && null !== $this->prices->regularPrice($gift, false)) {
            $found[] = $this->priceGuard->discount($shops, sprintf('the gift product #%d of %s', $gift, $subject), 100.0);
        }

        return array_values(array_filter($found));
    }

    /**
     * @param int|list<int> $shops
     */
    private function amountBreach(\CartRule $rule, float $amount, int $idShop, string $subject, int|array $shops): ?LimitBreach
    {
        $reductionProduct = (int) $rule->reduction_product;
        if ($reductionProduct > 0) {
            $rate = $this->prices->conversionRate((int) $rule->reduction_currency, $idShop);
            if (null === $rate) {
                return $this->priceGuard->unmeasured($shops, $subject, 'the currency of the amount has no conversion rate on this shop');
            }
            // The customer may have any combination in the cart: the cheapest one gets the largest discount.
            $price = $this->prices->regularPrice($reductionProduct, (bool) $rule->reduction_tax, $this->cartRules->cheapestCombination($reductionProduct, $idShop));
            if (null === $price) {
                // A product at 0: there is nothing to take off.
                return null;
            }

            return $this->priceGuard->discount($shops, $subject, min(100.0, $amount / ($price * $rate) * 100));
        }
        $minimum = (float) $rule->minimum_amount;
        if ($minimum > 0
            && (int) $rule->minimum_amount_currency === (int) $rule->reduction_currency
            && (bool) $rule->minimum_amount_tax === (bool) $rule->reduction_tax
        ) {
            return $this->priceGuard->discount($shops, $subject, min(100.0, $amount / $minimum * 100));
        }
        $rate = $this->prices->conversionRate((int) $rule->reduction_currency, $idShop);
        $average = null === $rate ? null : $this->averageOrderValue($idShop);
        if (null === $rate || null === $average) {
            return $this->priceGuard->unmeasured(
                $shops,
                $subject,
                null === $rate
                    ? 'the currency of the amount has no conversion rate on this shop'
                    : sprintf('no minimum amount to compare the amount with, and no valid order in the last %d days', self::AVERAGE_ORDER_DAYS)
            );
        }

        return $this->priceGuard->discount(
            $shops,
            sprintf('%s (against the average order of %s tax excluded)', $subject, number_format($average, 2, '.', '')),
            min(100.0, $amount / $rate / $average * 100)
        );
    }

    private function averageOrderValue(int $idShop): ?float
    {
        if (!array_key_exists($idShop, $this->averageOrderValues)) {
            $this->averageOrderValues[$idShop] = $this->cartRules->averageOrderValue($idShop, self::AVERAGE_ORDER_DAYS);
        }

        return $this->averageOrderValues[$idShop];
    }

    private function load(int $idCartRule, int $idShop): \CartRule
    {
        $rule = new \CartRule($idCartRule);
        if (!\Validate::isLoadedObject($rule)) {
            throw new NotFoundException(sprintf('Cart rule #%d does not exist.', $idCartRule));
        }
        if ($rule->shop_restriction && !in_array($idShop, $this->cartRules->restrictedShopIds($idCartRule), true)) {
            throw new NotFoundException(sprintf('Cart rule #%d does not apply to this shop.', $idCartRule));
        }

        return $rule;
    }

    private function assertManageable(\CartRule $rule, \Employee $employee): void
    {
        $shops = $rule->shop_restriction
            ? $this->cartRules->restrictedShopIds((int) $rule->id)
            : array_map('intval', \Shop::getShops(false, null, true));
        ShopAuthority::assertManagesAll($shops, $employee, 'cart rule');
    }

    private function apply(\CartRule $rule, CartRuleChanges $changes, int $idShop, ?int $idCartRule): void
    {
        foreach ($changes->scalarFields as $property => $value) {
            $rule->{$property} = $value;
        }

        if (null !== $changes->names) {
            $names = is_array($rule->name) ? $rule->name : [];
            foreach ($changes->names as $id => $value) {
                $names[$id] = $value;
            }
            $defaultIdLang = (int) \Configuration::get('PS_LANG_DEFAULT', null, null, $idShop);
            foreach ($this->languages->languageIds($idShop) as $id) {
                if (!isset($names[$id]) || '' === trim((string) $names[$id])) {
                    $names[$id] = (string) ($names[$defaultIdLang] ?? array_values($changes->names)[0]);
                }
            }
            $rule->name = $names;
        }

        if ($changes->generateCode) {
            do {
                $code = strtoupper(\Tools::passwdGen(10, 'NO_NUMERIC'));
            } while ($this->cartRules->idByCode($code) > 0);
            $rule->code = $code;
        }
    }

    private function validate(\CartRule $rule, int $idShop, ?int $idCartRule): void
    {
        $percent = (float) $rule->reduction_percent;
        $amount = (float) $rule->reduction_amount;

        if ($percent > 0 && $amount > 0) {
            throw new InvalidArgumentsException('Use either reduction_percent or reduction_amount, not both.');
        }
        if (!$rule->free_shipping && $percent <= 0 && $amount <= 0 && (int) $rule->gift_product <= 0) {
            throw new InvalidArgumentsException('A cart rule needs an action: free_shipping, reduction_percent, reduction_amount or gift_product.');
        }

        $reductionProduct = (int) $rule->reduction_product;
        if (-2 === $reductionProduct) {
            throw new InvalidArgumentsException('Discounts on a selection of products are not supported by this tool: use the back office.');
        }
        if (-1 === $reductionProduct && $percent <= 0) {
            throw new InvalidArgumentsException('reduction_product = -1 (cheapest product) only works with reduction_percent.');
        }
        if ($reductionProduct > 0 && !$this->catalog->productExistsInShop($reductionProduct, $idShop)) {
            throw new InvalidArgumentsException(sprintf('Product #%d (reduction_product) does not exist in this shop.', $reductionProduct));
        }
        if ((int) $rule->gift_product > 0 && !$this->catalog->productExistsInShop((int) $rule->gift_product, $idShop)) {
            throw new InvalidArgumentsException(sprintf('Product #%d (gift_product) does not exist in this shop.', (int) $rule->gift_product));
        }
        if ((int) $rule->id_customer > 0 && !$this->customers->isVisibleInShop((int) $rule->id_customer, $idShop)) {
            throw new InvalidArgumentsException(sprintf('Customer #%d does not exist.', (int) $rule->id_customer));
        }
        if (strtotime((string) $rule->date_to) <= strtotime((string) $rule->date_from)) {
            throw new InvalidArgumentsException('date_to must be after date_from.');
        }

        $code = trim((string) $rule->code);
        $rule->code = $code;
        if ('' !== $code) {
            $existing = $this->cartRules->idByCode($code);
            if ($existing > 0 && $existing !== $idCartRule) {
                // Codes are global: do not reveal the id of a rule belonging to another shop.
                $visible = !\Shop::isFeatureActive() || null !== $this->cartRules->findRowInShop($existing, $idShop);
                throw new ConflictException(
                    $visible
                        ? sprintf('The code "%s" is already used by cart rule #%d.', $code, $existing)
                        : sprintf('The code "%s" is already used.', $code),
                    'Choose another code, or pass generate_code=true to get a unique one.'
                );
            }
        }

        ObjectValidator::assertValid($rule, [
            'minimum_amount_tax' => 'minimum_amount_tax_incl',
            'minimum_amount_shipping' => 'minimum_amount_shipping_included',
            'reduction_tax' => 'reduction_amount_tax_incl',
            'reduction_exclude_special' => 'exclude_discounted_products',
        ]);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $reductionProduct = (int) $row['reduction_product'];

        return [
            'id_cart_rule' => (int) $row['id_cart_rule'],
            'name' => (string) ($row['name'] ?? ''),
            'code' => (string) $row['code'],
            'description' => (string) $row['description'],
            'active' => (bool) $row['active'],
            'date_from' => (string) $row['date_from'],
            'date_to' => (string) $row['date_to'],
            'quantity_remaining' => (int) $row['quantity'],
            'quantity_per_user' => (int) $row['quantity_per_user'],
            'priority' => (int) $row['priority'],
            'partial_use' => (bool) $row['partial_use'],
            'highlight' => (bool) $row['highlight'],
            'conditions' => [
                'id_customer' => (int) $row['id_customer'] ?: null,
                'minimum_amount' => Money::round($row['minimum_amount']),
                'minimum_amount_tax_incl' => (bool) $row['minimum_amount_tax'],
                'minimum_amount_shipping_included' => (bool) $row['minimum_amount_shipping'],
                'minimum_amount_currency' => (string) \Currency::getIsoCodeById((int) $row['minimum_amount_currency']),
                'other_restrictions' => array_keys(array_filter([
                    'country' => (bool) $row['country_restriction'],
                    'carrier' => (bool) $row['carrier_restriction'],
                    'customer_group' => (bool) $row['group_restriction'],
                    'cart_rule_combination' => (bool) $row['cart_rule_restriction'],
                    'product_selection' => (bool) $row['product_restriction'],
                    'shop' => (bool) $row['shop_restriction'],
                ])),
            ],
            'actions' => [
                'free_shipping' => (bool) $row['free_shipping'],
                'reduction_percent' => (float) $row['reduction_percent'],
                'reduction_amount' => Money::round($row['reduction_amount']),
                'reduction_amount_tax_incl' => (bool) $row['reduction_tax'],
                'reduction_currency' => (string) \Currency::getIsoCodeById((int) $row['reduction_currency']),
                'applies_to' => match (true) {
                    0 === $reductionProduct => 'order',
                    -1 === $reductionProduct => 'cheapest_product',
                    -2 === $reductionProduct => 'selected_products',
                    default => 'product',
                },
                'reduction_product' => $reductionProduct > 0 ? $reductionProduct : null,
                'exclude_discounted_products' => (bool) $row['reduction_exclude_special'],
                'gift_product' => (int) $row['gift_product'] ?: null,
            ],
            'date_add' => (string) $row['date_add'],
        ];
    }
}
