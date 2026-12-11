<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Order\CarrierLister;
use Mintfull\MintyMcpServer\Order\CarrierRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Shipping\CarrierEditor;
use Mintfull\MintyMcpServer\Shipping\CarrierReader;
use Mintfull\MintyMcpServer\Shipping\CarrierState;
use Mintfull\MintyMcpServer\Shipping\CarrierWriter;
use Mintfull\MintyMcpServer\Shipping\ShippingPreferences;
use Mintfull\MintyMcpServer\Shipping\ShippingSettingsStore;
use Mintfull\MintyMcpServer\ShopAdmin\ShopDirectory;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Carriers of the shop (Shipping > Carriers) and the shipping preferences (Shipping > Preferences).
 */
final class CarrierTools implements ToolProviderInterface
{
    /** Tool argument => setting of CarrierState, for carrier_update. */
    private const UPDATE_ARGUMENTS = [
        'name' => 'name',
        'delay' => 'delay',
        'tracking_url' => 'url',
        'is_free' => 'is_free',
        'handling_fees' => 'shipping_handling',
        'id_tax_rules_group' => 'id_tax_rules_group',
        'grade' => 'grade',
        'max_width' => 'max_width',
        'max_height' => 'max_height',
        'max_depth' => 'max_depth',
        'max_weight' => 'max_weight',
        'zones' => 'zones',
        'groups' => 'groups',
    ];
    private const NAME_MAX = 64;
    private const DELAY_MAX = 512;
    private const URL_MAX = 255;
    private const SIZE_MAX = 1_000_000;

    public function __construct(
        private readonly CarrierLister $carriers,
        private readonly LanguageResolver $languages,
        private readonly ?CarrierEditor $editor = null,
        private readonly ?ShippingPreferences $preferences = null,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $reader = new CarrierReader($db);

        return new self(
            new CarrierLister(new CarrierRepository($db)),
            new LanguageResolver(),
            new CarrierEditor($reader, new CarrierWriter($reader)),
            new ShippingPreferences(new ShippingSettingsStore(new ShopDirectory($db)), $reader)
        );
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'carriers_list',
                'List carriers',
                'Lists the carriers of this shop as Shipping > Carriers shows them (read only): id, name, transit time, enabled, free, how the cost '
                . 'is computed, tracking URL, zones served and shops. Disabled carriers are included unless active is given. The carriers ticked '
                . 'on products are read and changed with catalog_find_products and catalog_update_products (add_carriers, set_carriers...).',
                [
                    'active' => Schema::boolean('Only enabled (true) or only disabled (false) carriers.'),
                    'language' => Schema::language(),
                ],
                [],
                Capability::CARRIERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->carriers->list(
                    $ctx->idShop,
                    $this->languages->resolveIdLang($args->string('language', null, 5), $ctx->idShop, $ctx->idLang),
                    $args->bool('active')
                )
            ),
            ...$this->writeTools(),
        ];
    }

    /**
     * @return list<ToolDefinition>
     */
    private function writeTools(): array
    {
        $editor = $this->editor;
        $preferences = $this->preferences;
        if (null === $editor || null === $preferences) {
            return [];
        }
        $idCarrier = Schema::id('Carrier id (see carriers_list). An old version is followed to the version in use.');
        $allShops = Schema::boolean('Required (true) when the carrier is also offered on other shops: its settings are shared, the change applies there too (except the transit time and the tax rules group, set per shop).');
        $versioning = 'Like the back office, an edit may copy the carrier to a NEW id_carrier (PrestaShop 8: every save of the carrier form; '
            . 'PrestaShop 9: only when orders already use it). Orders keep the old id; products restricted to the carrier, cart rules and the default '
            . 'carrier follow the new one. The answer gives the id to use from now on.';

        return [
            new ToolDefinition(
                'carrier_get',
                'Carrier: read',
                'One carrier in full (read only): name, transit time per language, enabled, free, tracking URL, handling fees, tax rules group, '
                . 'billing (weight or price), out-of-range rule, size and weight limits, speed grade, zones, customer groups and shops served, the '
                . 'shipping grid (each range and its cost in each zone, tax excluded), how many orders use this version and whether the next edit '
                . 'creates a new version.',
                ['id_carrier' => $idCarrier],
                ['id_carrier'],
                Capability::CARRIERS_READ,
                fn (Args $args, AuthContext $ctx): array => $editor->get(
                    $args->requireInt('id_carrier', 1),
                    $ctx->idShop,
                    $ctx->idLang,
                    $this->isoCodes($ctx->idShop)
                )
            ),
            new ToolDefinition(
                'carrier_update',
                'Carrier: update settings',
                'Change settings of a carrier as its back office form: only the arguments given change. For the shipping grid use carrier_set_ranges, '
                . 'to enable or disable it carrier_set_active. ' . $versioning . ' Give dry_run true to see the before / after first.',
                [
                    'id_carrier' => $idCarrier,
                    'name' => Schema::string('Name shown to customers (64 characters at most).'),
                    'delay' => Schema::translatable('Transit time shown to customers, such as "Delivery in 2 days" (a string fills every language). Set for this shop only.'),
                    'tracking_url' => Schema::string('Tracking URL, @ is replaced by the tracking number ("" removes it).'),
                    'is_free' => Schema::boolean('Free shipping with this carrier (its grid and handling fees no longer apply).'),
                    'handling_fees' => Schema::boolean('Add the handling charge of the shipping preferences to the cost (makes the carrier paid).'),
                    'id_tax_rules_group' => Schema::integer('Tax rules group applied to the shipping cost, 0 for none (see tax_rules_groups_list). Set for this shop only.', 0),
                    'grade' => Schema::integer('Speed grade, 0 (slow) to 9 (fast).', 0, 9),
                    'max_width' => Schema::integer('Maximum package width, 0 = no limit.', 0, self::SIZE_MAX),
                    'max_height' => Schema::integer('Maximum package height, 0 = no limit.', 0, self::SIZE_MAX),
                    'max_depth' => Schema::integer('Maximum package depth, 0 = no limit.', 0, self::SIZE_MAX),
                    'max_weight' => Schema::number('Maximum package weight, 0 = no limit.', 0),
                    'zones' => Schema::idList('Zones served, the full list (replaces the current one). A new zone gets a cost of 0 in every range.'),
                    'groups' => Schema::idList('Customer groups allowed to use the carrier, the full list (at least one).'),
                    'all_shops' => $allShops,
                    'dry_run' => Schema::boolean('true: show the before / after and whether a new version would be created, nothing is written (default false).', false),
                ],
                ['id_carrier'],
                Capability::CARRIERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $editor->update(
                    $ctx,
                    $args->requireInt('id_carrier', 1),
                    $this->updateChanges($args, $ctx),
                    (bool) $args->bool('all_shops', false),
                    (bool) $args->bool('dry_run', false)
                ),
                readOnly: false,
                idempotent: false,
                undoable: true
            ),
            new ToolDefinition(
                'carrier_set_ranges',
                'Carrier: set the shipping grid',
                'Replace the shipping grid of a carrier: billing by weight or by order amount, the ranges and the cost (tax excluded, default currency) '
                . 'of each range in each zone served, and what happens beyond the last range. A range covers "from" (included) to "to" (excluded). '
                . 'Runs as a dry run by default: show the user the grid before / after, wait for their go, then call again with dry_run false. '
                . $versioning,
                [
                    'id_carrier' => $idCarrier,
                    'billing' => Schema::enum([CarrierState::BILLING_WEIGHT, CarrierState::BILLING_PRICE], 'Ranges of cart weight or of order amount (default: unchanged).'),
                    'ranges' => [
                        'type' => 'array',
                        'description' => 'The full grid, replaces the current one. Each range: {"from": 0, "to": 5, "prices": [{"id_zone": 1, "price": 4.9}], "price": 6.5}; '
                            . '"price" is the cost of every zone not listed in "prices". Every zone of the carrier needs a cost.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'from' => ['type' => 'number'],
                                'to' => ['type' => 'number'],
                                'price' => ['type' => 'number'],
                                'prices' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => ['id_zone' => ['type' => 'integer'], 'price' => ['type' => 'number']],
                                        'required' => ['id_zone', 'price'],
                                    ],
                                ],
                            ],
                            'required' => ['from', 'to'],
                        ],
                    ],
                    'out_of_range' => Schema::enum(
                        [CarrierState::OUT_OF_RANGE_HIGHEST, CarrierState::OUT_OF_RANGE_DISABLED],
                        'Beyond the ranges: apply the cost of the highest range, or do not offer the carrier (default: unchanged).'
                    ),
                    'all_shops' => $allShops,
                    'dry_run' => Schema::boolean('true (default): show the grid before / after, nothing is written.', true),
                ],
                ['id_carrier', 'ranges'],
                Capability::CARRIERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $editor->setRanges(
                    $ctx,
                    $args->requireInt('id_carrier', 1),
                    $args->enum('billing', [CarrierState::BILLING_WEIGHT, CarrierState::BILLING_PRICE]),
                    $args->raw('ranges'),
                    $args->enum('out_of_range', [CarrierState::OUT_OF_RANGE_HIGHEST, CarrierState::OUT_OF_RANGE_DISABLED]),
                    (bool) $args->bool('all_shops', false),
                    (bool) $args->bool('dry_run', true)
                ),
                readOnly: false,
                idempotent: false,
                undoable: true
            ),
            new ToolDefinition(
                'carrier_set_active',
                'Carrier: enable or disable',
                'Enable or disable a carrier, as the switch of the carrier list (in place, no new version). Refuses to disable the last enabled '
                . 'carrier of a shop.',
                [
                    'id_carrier' => $idCarrier,
                    'active' => Schema::boolean('true to enable, false to disable.'),
                    'all_shops' => $allShops,
                    'dry_run' => Schema::boolean('true: check only, nothing is written (default false).', false),
                ],
                ['id_carrier', 'active'],
                Capability::CARRIERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $editor->setActive(
                    $ctx,
                    $args->requireInt('id_carrier', 1),
                    (bool) $args->bool('active'),
                    (bool) $args->bool('all_shops', false),
                    (bool) $args->bool('dry_run', false)
                ),
                readOnly: false,
                undoable: true
            ),
            new ToolDefinition(
                'shipping_preferences_get',
                'Shipping preferences: read',
                'The shipping preferences of this shop (read only), as Shipping > Preferences: free shipping from an order amount or a weight, '
                . 'handling charge, default carrier and how the carrier list is sorted, with the currency and weight unit, and where each value is defined.',
                [],
                [],
                Capability::CARRIERS_READ,
                fn (Args $args, AuthContext $ctx): array => $preferences->get($ctx->idShop)
            ),
            new ToolDefinition(
                'shipping_preferences_update',
                'Shipping preferences: update',
                'Change the shipping preferences of this shop: only the arguments given change. Free shipping from an amount compares the order total '
                . 'tax included, after discounts, without shipping; 0 turns a free shipping rule off. On a multistore installation the value is written '
                . 'for this shop only. Give dry_run true to see the before / after first.',
                [
                    'free_shipping_from_amount' => Schema::number('Free shipping from this order amount (default currency), 0 = off.', 0),
                    'free_shipping_from_weight' => Schema::number('Free shipping from this cart weight, 0 = off.', 0),
                    'handling_charge' => Schema::number('Handling charge, tax excluded, added by the carriers with handling fees on.', 0),
                    'default_carrier' => [
                        'description' => 'Default carrier: an enabled carrier id of this shop, or "best_price" / "best_grade".',
                        'anyOf' => [
                            ['type' => 'integer', 'minimum' => 1],
                            ['type' => 'string', 'enum' => array_keys(ShippingPreferences::DEFAULT_CARRIER_CHOICES)],
                        ],
                    ],
                    'carrier_sort' => Schema::enum(array_keys(ShippingPreferences::SORTS), 'Sort the carriers offered by price or by their position.'),
                    'carrier_sort_order' => Schema::enum(array_keys(ShippingPreferences::ORDERS), 'Ascending or descending.'),
                    'dry_run' => Schema::boolean('true: show the before / after, nothing is written (default false).', false),
                ],
                [],
                Capability::SHIPPING_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $preferences->update(
                    $ctx->idShop,
                    array_intersect_key($args->all(), ShippingPreferences::KEYS),
                    (bool) $args->bool('dry_run', false)
                ),
                readOnly: false,
                undoable: true
            ),
        ];
    }

    /**
     * The settings given to carrier_update, as CarrierState keys.
     *
     * @return array<string, mixed>
     */
    private function updateChanges(Args $args, AuthContext $ctx): array
    {
        $changes = [];
        foreach (self::UPDATE_ARGUMENTS as $argument => $setting) {
            if (!$args->has($argument)) {
                continue;
            }
            $changes[$setting] = match ($argument) {
                'name' => $args->requireString('name', self::NAME_MAX),
                'delay' => $this->languages->toLangValues($args->raw('delay'), 'delay', $ctx->idShop, $ctx->idLang, true, self::DELAY_MAX),
                'tracking_url' => (string) $args->string('tracking_url', '', self::URL_MAX),
                'is_free', 'handling_fees' => (bool) $args->bool($argument),
                'id_tax_rules_group' => (int) $args->int($argument, 0, 0),
                'grade' => (int) $args->int($argument, 0, 0, 9),
                'max_width', 'max_height', 'max_depth' => (int) $args->int($argument, 0, 0, self::SIZE_MAX),
                'max_weight' => (float) $args->float($argument, 0.0, 0.0),
                default => (array) $args->intList($argument),
            };
        }

        return $changes;
    }

    /**
     * @return array<int, string> iso code by id_lang
     */
    private function isoCodes(int $idShop): array
    {
        $codes = [];
        foreach ($this->languages->languages($idShop) as $language) {
            $codes[$language['id_lang']] = $language['iso_code'];
        }

        return $codes;
    }
}
