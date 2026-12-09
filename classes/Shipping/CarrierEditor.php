<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Shipping;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\ShopAuthority;

/**
 * Reads and edits one carrier as the carrier page of the back office does.
 *
 * An edit follows the version rule of the shop (CarrierVersioning): it may create a new version
 * of the carrier, whose id is returned. An id given for an old version (deleted = 1) is followed
 * to the version in use of the same id_reference.
 *
 * Every write is reported to the history as one carrier change (ChangeOperation::CARRIER, by
 * id_reference), undone by applying the settings before the change to the version then in use.
 */
class CarrierEditor
{
    /** Classes the history must not record object by object during a carrier write: reported as one carrier change. */
    public const SELF_REPORTED = ['Carrier', 'RangePrice', 'RangeWeight', 'Delivery'];

    /** Setting moved to the new version by the core when the carrier is copied (copyCarrierData()). */
    private const DEFAULT_CARRIER_KEY = 'PS_CARRIER_DEFAULT';

    public function __construct(
        private readonly CarrierReader $reader,
        private readonly CarrierWriter $writer,
    ) {
    }

    /**
     * One carrier in full, on the shop of the call.
     *
     * @param array<int, string> $languages iso code by id_lang
     *
     * @return array<string, mixed>
     */
    public function get(int $idCarrier, int $idShop, int $idLang, array $languages): array
    {
        [$id, $notes] = $this->resolve($idCarrier, $idShop);
        $row = (array) $this->reader->row($id);
        $state = (array) $this->reader->state($id, $idShop);
        $zones = $this->reader->zones();
        $groups = $this->reader->groups($idLang);
        $taxGroups = $this->reader->taxRulesGroups();
        $shopNames = $this->reader->shopNames();
        $zoneNames = array_map(static fn (array $zone): string => $zone['name'], $zones);
        $rule = CarrierVersioning::rule($this->reader->psVersion(), $this->reader->migratedCarrierPage());
        $orders = $this->reader->orderCount($id);
        $delay = [];
        foreach ($state['delay'] as $lang => $text) {
            $delay[$languages[$lang] ?? (string) $lang] = $text;
        }
        $module = (bool) $row['is_module'] && '' !== (string) $row['external_module_name'] ? (string) $row['external_module_name'] : null;
        $costsFromModule = null !== $module && (bool) $row['shipping_external'] && !(bool) $row['need_range'];
        $defaultCarrier = (int) \Configuration::get('PS_CARRIER_DEFAULT', null, null, $idShop);
        if (null !== $module) {
            $notes[] = $costsFromModule
                ? sprintf('The module %s computes the shipping costs of this carrier: its grid is not used.', $module)
                : sprintf('This carrier belongs to the module %s, which may change the costs of the grid.', $module);
        }
        if ($state['is_free']) {
            $notes[] = 'Free carrier: its grid and the handling charges are not used.';
        }
        foreach (RangeGrid::gaps($state['ranges']) as $gap) {
            $notes[] = sprintf('No range covers %s: PrestaShop applies the out-of-range rule there (%s).', $gap, $state['out_of_range']);
        }
        if ($this->reader->scopedCosts($id) > 0) {
            $notes[] = 'Some costs of this carrier were set for one shop or one shop group (older multistore setup): they take precedence over the grid shown here, and carrier_set_ranges refuses this carrier.';
        }

        return [
            'id_carrier' => $id,
            'id_reference' => $state['id_reference'],
            'name' => $this->label($state['name'], $idShop),
            'active' => $state['active'],
            'is_default_carrier' => $defaultCarrier === $id,
            'delay' => $delay,
            'tracking_url' => $state['url'],
            'grade' => $state['grade'],
            'is_free' => $state['is_free'],
            'billing' => $state['is_free'] ? 'free' : $state['billing'],
            'billing_of_the_grid' => $state['billing'],
            'out_of_range' => $state['out_of_range'],
            'handling_fees' => $state['shipping_handling'],
            'handling_charge' => round((float) \Configuration::get('PS_SHIPPING_HANDLING', null, null, $idShop), 6),
            'tax_rules_group' => ['id_tax_rules_group' => $state['id_tax_rules_group'], 'name' => $taxGroups[$state['id_tax_rules_group']] ?? null],
            'limits' => [
                'max_width' => $state['max_width'],
                'max_height' => $state['max_height'],
                'max_depth' => $state['max_depth'],
                'max_weight' => $state['max_weight'],
                'note' => '0 means no limit. Sizes in the dimension unit of the shop, weight in its weight unit.',
            ],
            'units' => [
                'currency' => (string) \Currency::getIsoCodeById((int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop)),
                'weight' => (string) \Configuration::get('PS_WEIGHT_UNIT', null, null, $idShop),
                'dimension' => (string) \Configuration::get('PS_DIMENSION_UNIT', null, null, $idShop),
            ],
            'zones' => array_map(static fn (int $zone): array => ['id_zone' => $zone, 'name' => $zones[$zone]['name'] ?? '', 'active' => $zones[$zone]['active'] ?? false], $state['zones']),
            'groups' => array_map(static fn (int $group): array => ['id_group' => $group, 'name' => $groups[$group] ?? ''], $state['groups']),
            'shops' => array_map(static fn (int $shop): array => ['id_shop' => $shop, 'name' => $shopNames[$shop] ?? ''], $state['shops']),
            'ranges' => array_map(static fn (array $range): array => [
                'from' => $range['from'],
                'to' => $range['to'],
                'prices' => RangeGrid::named($range['prices'], $zoneNames),
            ], $state['ranges']),
            'ranges_note' => 'Each range covers "from" (included) to "to" (excluded), in the weight unit or the currency of the shop (order amount); costs are tax excluded, in the default currency.',
            'module' => $module,
            'costs_from_module' => $costsFromModule,
            'orders_with_this_version' => $orders,
            'restricted_products' => $this->reader->restrictedProducts($state['id_reference'], $idShop),
            'next_edit_creates_a_new_version' => CarrierVersioning::copies($rule, ['name'], $orders),
            'versioning' => CarrierVersioning::explain($rule),
            'notes' => $notes,
        ];
    }

    /**
     * Changes settings of the carrier: only the keys of $changes (CarrierState::SETTINGS except
     * billing and ranges, set with setRanges()).
     *
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    public function update(AuthContext $ctx, int $idCarrier, array $changes, bool $allShops, bool $dryRun): array
    {
        [$id, $notes] = $this->resolve($idCarrier, $ctx->idShop);
        $current = (array) $this->reader->state($id, $ctx->idShop);
        $changes = $this->checkedChanges($changes, $current, $ctx->idLang);
        $target = CarrierState::with($current, $changes);
        $changed = CarrierState::changedKeys($current, $target);
        $this->guardShops($ctx, $current, $changed, $allShops);
        $added = array_values(array_diff($target['zones'], $current['zones']));
        if ([] !== $added && [] !== $target['ranges']) {
            $notes[] = sprintf('Zone(s) %s get a cost of 0 in every range, as in the back office: set their costs with carrier_set_ranges.', implode(', ', $added));
        }

        return $this->apply($ctx->idShop, $id, $current, $target, $dryRun, $notes);
    }

    /**
     * Replaces the shipping grid: billing (weight or price), ranges and the cost of each range in
     * each zone, and the out-of-range rule.
     *
     * @return array<string, mixed>
     */
    public function setRanges(AuthContext $ctx, int $idCarrier, ?string $billing, mixed $ranges, ?string $outOfRange, bool $allShops, bool $dryRun): array
    {
        [$id, $notes] = $this->resolve($idCarrier, $ctx->idShop);
        $row = (array) $this->reader->row($id);
        $current = (array) $this->reader->state($id, $ctx->idShop);
        if ((bool) $row['is_module'] && (bool) $row['shipping_external'] && !(bool) $row['need_range']) {
            throw new ConflictException(
                sprintf('The module %s computes the shipping costs of this carrier: it has no grid to set.', (string) $row['external_module_name']),
                'Change the costs in the configuration of that module.'
            );
        }
        if ($current['is_free']) {
            throw new ConflictException('This carrier is free: PrestaShop does not use its grid.', 'Call carrier_update with is_free false first, if the user wants paid shipping.');
        }
        if ($this->reader->scopedCosts($id) > 0) {
            throw new ConflictException(
                'Some costs of this carrier were set for one shop or one shop group (older multistore setup): a grid for every shop would not apply there.',
                'Edit this grid in the back office (Shipping > Carriers), in the "All shops" context.'
            );
        }
        $changes = ['ranges' => RangeGrid::parse($ranges, $current['zones'])];
        if (null !== $billing) {
            $changes['billing'] = $billing;
        }
        if (null !== $outOfRange) {
            $changes['out_of_range'] = $outOfRange;
        }
        $target = CarrierState::with($current, $changes);
        $changed = CarrierState::changedKeys($current, $target);
        if (in_array('billing', $changed, true)) {
            // The grid of the other billing is not read: compared as a new grid.
            $notes[] = sprintf('The carrier is now billed by %s: the ranges are in the %s.', $target['billing'], CarrierState::BILLING_PRICE === $target['billing'] ? 'currency of the shop (order amount, tax included as the cart computes it)' : 'weight unit of the shop');
        }
        foreach (RangeGrid::gaps($target['ranges']) as $gap) {
            $notes[] = sprintf('No range covers %s: PrestaShop applies the out-of-range rule there (%s).', $gap, $target['out_of_range']);
        }
        $this->guardShops($ctx, $current, $changed, $allShops);
        $zoneNames = array_map(static fn (array $zone): string => $zone['name'], $this->reader->zones());
        $before = in_array('billing', $changed, true) ? [] : $current['ranges'];

        return ['grid' => RangeGrid::compare($before, $target['ranges'], $zoneNames)]
            + $this->apply($ctx->idShop, $id, $current, $target, $dryRun, $notes);
    }

    /**
     * Enables or disables the carrier in place, as the switch of the carrier list. Refuses to
     * disable the last enabled carrier of a shop.
     *
     * @return array<string, mixed>
     */
    public function setActive(AuthContext $ctx, int $idCarrier, bool $active, bool $allShops, bool $dryRun): array
    {
        [$id, $notes] = $this->resolve($idCarrier, $ctx->idShop);
        $current = (array) $this->reader->state($id, $ctx->idShop);
        $target = CarrierState::with($current, ['active' => $active]);
        $this->guardShops($ctx, $current, CarrierState::changedKeys($current, $target), $allShops);

        return $this->apply($ctx->idShop, $id, $current, $target, $dryRun, $notes);
    }

    /**
     * Puts back settings recorded by the history on the version in use of the carrier (undo).
     * Follows the version rule, as any edit. Only $keys are put back, as the undo preview lists
     * them: a setting changed by a later edit keeps its value.
     *
     * @param array<string, mixed> $state CarrierState to restore
     * @param list<string> $keys settings to put back
     *
     * @return int the id of the version that holds the settings now
     */
    public function restore(int $idReference, array $state, array $keys, int $idShop): int
    {
        $id = $this->reader->liveVersion($idReference);
        $current = null === $id ? null : $this->reader->state($id, $idShop);
        if (null === $id || null === $current) {
            throw new \RuntimeException(sprintf('No carrier of reference %d is in use any more.', $idReference));
        }
        $target = CarrierState::with($current, CarrierState::only($state, array_values(array_intersect($keys, CarrierState::SETTINGS))));
        $result = $this->apply($idShop, $id, $current, $target, false, []);

        return (int) $result['id_carrier'];
    }

    /**
     * @param list<string> $notes
     * @param array<string, mixed> $current
     * @param array<string, mixed> $target
     *
     * @return array<string, mixed>
     */
    private function apply(int $idShop, int $id, array $current, array $target, bool $dryRun, array $notes): array
    {
        $changed = CarrierState::changedKeys($current, $target);
        $rule = CarrierVersioning::rule($this->reader->psVersion(), $this->reader->migratedCarrierPage());
        $hasOrders = $this->reader->hasOrders($id);
        $copies = CarrierVersioning::copies($rule, $changed, (int) $hasOrders);
        $result = [
            'dry_run' => $dryRun,
            'id_carrier' => $id,
            'id_reference' => $current['id_reference'],
            'name' => $this->label($target['name'], $idShop),
            'changed' => $changed,
            'before' => CarrierState::jsonObject(CarrierState::only($current, array_values(array_diff($changed, ['ranges'])))),
            'after' => CarrierState::jsonObject(CarrierState::only($target, array_values(array_diff($changed, ['ranges'])))),
            'new_version' => $copies,
            'versioning' => CarrierVersioning::explain($rule),
        ];
        if ([] === $changed) {
            $notes[] = 'The carrier already has these settings: nothing to change.';

            return $result + ['notes' => $notes];
        }
        if (in_array('active', $changed, true) && !$target['active']) {
            $notes = array_merge($notes, $this->guardLastActive($current, $id, $idShop));
        }
        if ($target['is_free'] && in_array('is_free', $changed, true)) {
            $notes[] = 'A free carrier ignores its grid and the handling charges; the grid is kept for when it becomes paid again.';
        }
        $this->writer->validate($id, $idShop, $target, $changed);
        if ($dryRun) {
            if ($copies) {
                $notes[] = sprintf('Saving creates a new version of this carrier with a new id_carrier%s; id_carrier %d stays for the orders placed with it.', $hasOrders ? ' (orders already use this version)' : '', $id);
            }

            return $result + ['notes' => $notes];
        }

        $recording = ChangeCapture::active();
        $recording?->reportsItself(self::SELF_REPORTED);
        $recording?->carrierWillChange($current['id_reference']);
        if ($copies) {
            // The default carrier follows the version as a side effect: an undo must not point it back to the old one.
            $recording?->ignoresConfiguration(self::DEFAULT_CARRIER_KEY);
        }
        // One transaction: a write that fails after the copy leaves the old version in use.
        $targetId = $this->writer->atomically(function () use ($copies, $id, $idShop, $current, $target, $changed): int {
            if (!$copies) {
                $this->writer->write($id, $idShop, $current, $target, $changed);

                return $id;
            }
            $copy = $this->writer->copyVersion($id, $idShop);
            $copied = (array) $this->reader->state($copy, $idShop);
            $this->writer->write($copy, $idShop, $copied, $target, CarrierState::changedKeys($copied, $target));

            return $copy;
        });
        if (!CarrierVersioning::isListToggle($changed)) {
            $this->writer->carrierUpdated($id, $targetId);
        }
        $after = (array) $this->reader->state($targetId, $idShop);
        $result['id_carrier'] = $targetId;
        $result['after'] = CarrierState::jsonObject(CarrierState::only($after, array_values(array_diff($changed, ['ranges']))));
        if ($copies) {
            $result['previous_id_carrier'] = $id;
            $notes[] = sprintf('Carrier %d was copied to a new version, id_carrier %d (same id_reference %d): use %d from now on. Orders placed with %d keep it.', $id, $targetId, $current['id_reference'], $targetId, $id);
        }

        return $result + ['notes' => array_values(array_filter($notes))];
    }

    /**
     * The version in use of the carrier given, on the shop of the call.
     *
     * @return array{0: int, 1: list<string>} [id_carrier, notes]
     */
    private function resolve(int $idCarrier, int $idShop): array
    {
        $row = $this->reader->row($idCarrier);
        if (null === $row) {
            throw new NotFoundException(sprintf('Carrier %d not found.', $idCarrier), 'List the carriers with carriers_list.');
        }
        $notes = [];
        $id = $idCarrier;
        if ((bool) $row['deleted']) {
            $live = $this->reader->liveVersion((int) $row['id_reference']);
            if (null === $live) {
                throw new NotFoundException(sprintf('Carrier %d was deleted.', $idCarrier), 'List the carriers with carriers_list.');
            }
            $id = $live;
            $notes[] = sprintf('id_carrier %d is an old version of this carrier (kept for past orders): the version in use is %d, used here.', $idCarrier, $live);
        }
        if (!in_array($idShop, $this->reader->shops($id), true)) {
            throw new NotFoundException(sprintf('Carrier %d is not offered on this shop.', $id), 'List the carriers of this shop with carriers_list.');
        }

        return [$id, $notes];
    }

    /**
     * The carrier row, its zones and groups are shared by its shops, and a new version replaces
     * it on all of them: a carrier also on other shops needs all_shops and an employee who
     * manages each of them.
     *
     * @param array<string, mixed> $current
     * @param list<string> $changed
     */
    private function guardShops(AuthContext $ctx, array $current, array $changed, bool $allShops): void
    {
        if ([] === $changed) {
            return;
        }
        $shops = $current['shops'];
        ShopAuthority::assertManagesAll($shops, $ctx->employee, 'carrier');
        $others = array_values(array_diff($shops, [$ctx->idShop]));
        if ([] !== $others && !$allShops) {
            $names = $this->reader->shopNames();
            throw new ConflictException(
                sprintf(
                    'This carrier is also offered on %s: its settings are shared, so the change applies there too. Tell the user, then call again with all_shops true if they agree.',
                    implode(', ', array_map(static fn (int $shop): string => sprintf('"%s" (#%d)', $names[$shop] ?? '', $shop), $others))
                ),
                'Name the shops to the user and wait for their go before calling again with all_shops true.'
            );
        }
    }

    /**
     * @param array<string, mixed> $current
     *
     * @return list<string>
     */
    private function guardLastActive(array $current, int $id, int $idShop): array
    {
        $names = $this->reader->shopNames();
        foreach ($current['shops'] as $shop) {
            if (0 === $this->reader->otherActiveCarriers($shop, $current['id_reference'])) {
                throw new ConflictException(
                    sprintf('This is the last enabled carrier of the shop "%s" (#%d): disabling it would leave customers no way to order.', $names[$shop] ?? '', $shop),
                    'Enable another carrier first (carrier_set_active), then disable this one.'
                );
            }
        }
        if ($id === (int) \Configuration::get('PS_CARRIER_DEFAULT', null, null, $idShop)) {
            return ['This carrier is the default carrier of the shop: PrestaShop picks another enabled carrier for new carts. Choose a new default with shipping_preferences_update.'];
        }

        return [];
    }

    /**
     * Checks the settings given to carrier_update against the shop: zones, groups and tax rules
     * group that exist, and the free shipping / handling fees rule of the carrier form.
     *
     * @param array<string, mixed> $changes
     * @param array<string, mixed> $current
     *
     * @return array<string, mixed>
     */
    private function checkedChanges(array $changes, array $current, int $idLang): array
    {
        if ([] === $changes) {
            throw new InvalidArgumentsException('Nothing to change: give at least one setting.', 'See carrier_get for the current settings.');
        }
        if (isset($changes['zones'])) {
            $unknown = array_values(array_diff($changes['zones'], array_keys($this->reader->zones())));
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(sprintf('Unknown zone(s): %s.', implode(', ', $unknown)), 'Zones are listed by carrier_get and in International > Locations > Zones.', ['zones' => 'unknown']);
            }
        }
        if (isset($changes['groups'])) {
            if ([] === $changes['groups']) {
                throw new InvalidArgumentsException('A carrier needs at least one customer group, or no customer can choose it.', null, ['groups' => 'empty']);
            }
            $unknown = array_values(array_diff($changes['groups'], array_keys($this->reader->groups($idLang))));
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(sprintf('Unknown customer group(s): %s.', implode(', ', $unknown)), null, ['groups' => 'unknown']);
            }
        }
        if (isset($changes['id_tax_rules_group']) && 0 !== $changes['id_tax_rules_group']
            && !array_key_exists($changes['id_tax_rules_group'], $this->reader->taxRulesGroups())
        ) {
            throw new InvalidArgumentsException(
                sprintf('Unknown tax rules group %d.', $changes['id_tax_rules_group']),
                'List them with tax_rules_groups_list; 0 means no tax.',
                ['id_tax_rules_group' => 'unknown']
            );
        }
        // As EditCarrierHandler: a free carrier has no handling fees, and handling fees make it paid.
        $free = $changes['is_free'] ?? null;
        $handling = $changes['shipping_handling'] ?? null;
        if (true === $free && true === $handling) {
            throw new InvalidArgumentsException('A free carrier cannot add handling fees.', 'Give is_free true or handling_fees true, not both.', ['handling_fees' => 'conflict']);
        }
        if (true === $free && null === $handling) {
            $changes['shipping_handling'] = false;
        }
        if (true === $handling && null === $free) {
            $changes['is_free'] = false;
        }

        return $changes;
    }

    private function label(string $name, int $idShop): string
    {
        // The core stores the shop's own pickup carrier as "0" and shows the shop name.
        return '0' === $name ? (string) \Configuration::get('PS_SHOP_NAME', null, null, $idShop) : $name;
    }
}
