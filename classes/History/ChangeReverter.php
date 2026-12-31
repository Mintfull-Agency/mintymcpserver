<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Catalog\ProductShopPlan;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Shipping\CarrierState;
use Mintfull\MintyMcpServer\ShopAdmin\CacheClearer;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleImpact;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleSwitcher;
use Mintfull\MintyMcpServer\Stock\StockGateway;
use Mintfull\MintyMcpServer\Stock\StockRepository;

/**
 * Puts back what a change set changed.
 *
 * Nothing is overwritten silently: when a field no longer holds what the change wrote (edited in
 * the back office since, or by a later change), the whole revert is refused and the later change
 * sets are named, so they can be undone first. The revert is itself recorded as a change set, so
 * it can be undone too.
 *
 * A stock change is undone by the opposite stock movement, with no check on the quantity (sales
 * moved it since, on purpose); a module switch is undone by switching it back, refused when that
 * would need a confirmation module_set_active asks for.
 *
 * A row of a module table (SqlWrites) is written back by SQL: its old columns, deleted when the
 * change inserted it, inserted again when the change deleted it. Only the columns the change wrote
 * are compared: a date or another column edited since does not block the undo.
 */
class ChangeReverter
{
    /** The object no longer belongs to the shop of the change, or belongs to shops the employee cannot manage. */
    public const BLOCKER_SHOPS = 'shops_not_managed';
    /** A configuration value written for another shop during the call. */
    public const BLOCKER_OTHER_SHOP = 'other_shop';
    /** A customer account created by the change: never removed by an undo. */
    public const BLOCKER_ACCOUNT = 'customer_account';

    // Stock (phase 2) ---------------------------------------------------------------------------
    /** The employee may not manage every shop that sells from this stock. */
    public const BLOCKER_STOCK_SHOPS = 'stock_shops_not_managed';
    /** A pack whose quantity is that of its products: there is no stock of its own to move. */
    public const BLOCKER_STOCK_PACK = StockLedger::PACK_WITHOUT_OWN_STOCK;

    // Modules (phase 2) -------------------------------------------------------------------------
    /** Switching the module back needs a confirmation: module_set_active asks for it, an undo cannot. */
    public const BLOCKER_USE_MODULE_TOOL = 'use_module_set_active';
    /** The employee may not configure the module, or not on every shop concerned. */
    public const BLOCKER_MODULE_NOT_ALLOWED = 'module_not_allowed';
    /** Conflict reasons behind BLOCKER_USE_MODULE_TOOL. */
    public const MODULE_SELF = 'module_self';
    public const MODULE_IMPACT = 'module_impact';
    public const MODULE_OVERRIDES = 'module_overrides';
    /** The shops of a product would lose its default shop, which PrestaShop never takes it off. */
    public const CONFLICT_DEFAULT_SHOP = 'default_shop_removed';
    /** Taking a product off a shop with the multistore feature off would delete it. */
    public const CONFLICT_MULTISTORE_OFF = 'multistore_off';
    /** The advanced stock management handles the product's stock: taking it off a shop deletes it everywhere. */
    public const CONFLICT_ADVANCED_STOCK = 'advanced_stock_managed';
    /** A product added back to a shop gets the values of its default shop and no stock, not what it had there. */
    public const NOT_RESTORED_SHOP_VALUES = 'shop_values';

    /**
     * @param StockLedger|null $stock null: the PrestaShop one, built on first use
     * @param ModuleStates|null $modules null: the PrestaShop one, built on first use
     * @param TableRows|null $tableRows null: the PrestaShop one, built on first use
     */
    public function __construct(
        private readonly ChangeStore $store,
        private readonly ShopObjects $shop,
        private readonly ModuleLogger $logger,
        private ?StockLedger $stock = null,
        private ?ModuleStates $modules = null,
        private ?TableRows $tableRows = null,
    ) {
    }

    /**
     * What a revert would do, object by object, and what stands in its way.
     *
     * @param int|null $idEmployee who would undo it: the rights that depend on the employee (shops of
     *                             a shared stock, module rights) are checked only when given
     *
     * @param bool $seesEveryone false: the later changes named are only those of $idEmployee (the ids
     *                           and the work of other employees stay theirs)
     * @param list<int> $settledSetIds later change sets that do not count as later work: those of a
     *                                 batch undone before this one, and the undos that batch made
     *
     * @return array{change_id: int, can_revert: bool, blocker: string|null, later_change_ids: list<int>, objects: list<array<string, mixed>>}
     */
    public function preview(ChangeSet $set, ?int $idEmployee = null, bool $seesEveryone = true, array $settledSetIds = []): array
    {
        if ($set->outline) {
            // Its values are cut: comparing or writing them back would be wrong.
            throw new \LogicException(sprintf('Change set %d was loaded as an outline: load it with ChangeStore::find() to undo it.', $set->id));
        }
        $objects = [];
        $hasConflict = false;
        $stepBlocker = null;
        foreach ($set->records as $record) {
            $step = $this->plan($set->idShop, $record, $idEmployee, $set, $settledSetIds);
            $hasConflict = $hasConflict || [] !== $step['conflicts'];
            $stepBlocker ??= $step['blocker'] ?? null;
            unset($step['blocker']);
            $objects[] = $step;
        }

        $blocker = $set->blocker() ?? ([] === $set->records ? ChangeSet::NOTE_EXPIRED : null);
        // A rule of the object itself (stock, module) comes before "changed since": undoing the later
        // changes first would not lift it.
        $blocker ??= $stepBlocker;
        $later = [];
        if (null === $blocker && $hasConflict) {
            $blocker = 'changed_since';
            $later = array_values(array_diff($this->store->laterChangesOf(
                $set->idShop,
                array_map(static fn (ChangeRecord $record): string => $record->objectRef(), $set->records),
                $set->id,
                $seesEveryone ? null : $idEmployee
            ), $settledSetIds));
        }

        return [
            'change_id' => $set->id,
            'can_revert' => null === $blocker,
            'blocker' => $blocker,
            'later_change_ids' => $later,
            'objects' => $objects,
        ];
    }

    /**
     * @return array{revert_change_id: int|null, preview: array<string, mixed>}
     *
     * @param list<int> $settledSetIds see preview()
     *
     * @throws RevertFailed when the revert is refused, or stopped half way
     */
    public function revert(ChangeSet $set, int $idEmployee, ?int $idToken, int $idLang, bool $seesEveryone = true, array $settledSetIds = []): array
    {
        if ($set->outline) {
            throw new \LogicException(sprintf('Change set %d was loaded as an outline: load it with ChangeStore::find() to undo it.', $set->id));
        }
        $preview = $this->preview($set, $idEmployee, $seesEveryone, $settledSetIds);
        if (!$preview['can_revert']) {
            throw new RevertFailed($preview, null);
        }
        // Taken before any write: a second undo of the same set (double click, retry) stops here.
        if (!$this->store->claim($set->id)) {
            $preview['can_revert'] = false;
            $preview['blocker'] = ChangeSet::NOTE_IN_PROGRESS;

            throw new RevertFailed($preview, null);
        }

        $recording = new ChangeRecording(UndoPolicy::REVERT_TOOL, $set->idShop, $idLang, $this->shop, tableRows: $this->tableRows);
        $own = ChangeCapture::begin($recording);
        $failure = null;
        try {
            // Last write first: an object created then updated by the call is handled in the right order.
            foreach (array_reverse($set->records) as $record) {
                $this->undo($set->idShop, $record, $recording, $idEmployee);
            }
        } catch (\Throwable $e) {
            $failure = $e;
        } finally {
            if ($own) {
                ChangeCapture::end($recording);
            }
        }

        $written = $recording->records();
        $idRevert = $this->store->save(
            $set->idShop,
            $idEmployee,
            $idToken,
            UndoPolicy::REVERT_TOOL,
            null === $failure ? ChangeSet::STATUS_DONE : ChangeSet::STATUS_FAILED,
            $written,
            $recording->note(),
            $set->id,
            true
        );

        if (null !== $failure) {
            $this->logger->error(sprintf('History: revert of change %d stopped: %s', $set->id, $failure->getMessage()), [
                'id_shop' => $set->idShop,
                'id_change_set' => $set->id,
                'revert_change_set' => $idRevert,
            ], $idEmployee);

            if ([] === $written) {
                // Nothing written: given back, it can be undone again.
                $this->store->release($set->id);
            } elseif (null !== $idRevert) {
                // Part of it was put back (a stock move cannot tell it was already undone): never
                // undone a second time. Undoing the partial set puts the shop back as it was.
                $this->store->markReverted($set->id, $idRevert);
            }
            // Written but not saved: the set stays marked as being undone, never undone again.

            throw new RevertFailed($preview, $idRevert, $failure->getMessage());
        }
        if (null !== $idRevert) {
            $this->store->markReverted($set->id, $idRevert);
        }
        // Not saved: the set stays marked as being undone, never undone a second time.

        return ['revert_change_id' => $idRevert, 'preview' => $preview];
    }

    /**
     * @param list<int> $settledSetIds see preview()
     *
     * @return array{type: string, id: int, label: string, operation: string, action: string, fields: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, not_restored: list<string>, deletion_reason: string|null, blocker?: string}
     */
    private function plan(int $idShop, ChangeRecord $record, ?int $idEmployee, ?ChangeSet $set = null, array $settledSetIds = []): array
    {
        $step = [
            'type' => $record->objectType,
            'id' => $record->objectId,
            'label' => $record->label,
            'operation' => $record->operation->value,
            'action' => 'none',
            'fields' => [],
            'conflicts' => [],
            // Deletions (phase 2): what a recreation does not give back, why a deletion cannot be undone.
            'not_restored' => [],
            'deletion_reason' => null,
        ];

        switch ($record->operation) {
            case ChangeOperation::UPDATE:
                $diff = self::diffOf($record);
                $object = $this->shop->load($record->objectType, $record->objectId, $idShop);
                if (null === $object) {
                    $step['conflicts'][] = ['reason' => 'deleted_since'];
                    break;
                }
                $step['action'] = 'restore_fields';
                $step = $this->shopRule($idShop, $object, $idEmployee, $step);
                // "now" is the value in the shop today, which may differ from what the change wrote.
                $current = ObjectDiff::read($object, (array) $this->shop->fields($record->objectType));
                foreach ($diff['fields'] as $name => $sides) {
                    $step['fields'][] = ['field' => $name, 'id_lang' => null, 'now' => $current['fields'][$name] ?? null, 'restored' => $sides[ObjectDiff::BEFORE]];
                }
                foreach ($diff['lang'] as $name => $values) {
                    foreach ($values as $idLang => $sides) {
                        $step['fields'][] = ['field' => $name, 'id_lang' => (int) $idLang, 'now' => $current['lang'][$name][$idLang] ?? null, 'restored' => $sides[ObjectDiff::BEFORE]];
                    }
                }
                foreach (ObjectDiff::conflicts($diff, $current) as $conflict) {
                    $step['conflicts'][] = ['reason' => 'field_changed_since'] + $conflict;
                }
                foreach ($diff['fields'] as $name => $sides) {
                    // A code or an e-mail taken since by another object would end up twice.
                    if ($this->shop->valueTaken($record->objectType, $record->objectId, (string) $name, $sides[ObjectDiff::BEFORE])) {
                        $step['conflicts'][] = ['reason' => 'value_taken_since', 'field' => (string) $name];
                    }
                }
                // Dates or buyers put back may meet a specific price written since: PrestaShop would
                // then pick one by its dates only, or refuse the row. An overlap already there is not ours.
                $restored = $current['fields'];
                foreach ($diff['fields'] as $name => $sides) {
                    $restored[$name] = $sides[ObjectDiff::BEFORE];
                }
                $clashes = array_values(array_diff(
                    $this->shop->clashingObjects($record->objectType, $record->objectId, $restored),
                    $this->shop->clashingObjects($record->objectType, $record->objectId, $current['fields'])
                ));
                if ([] !== $clashes) {
                    $step['conflicts'][] = ['reason' => DeletionPolicy::CONFLICT_OVERLAPPING_PRICE, 'ids' => $clashes];
                }
                break;

            case ChangeOperation::CREATE:
                $object = $this->shop->load($record->objectType, $record->objectId, $idShop);
                if (null === $object) {
                    // Already gone: nothing left to remove.
                    $step['action'] = 'already_removed';
                    break;
                }
                $step['action'] = 'delete';
                if (ObjectRights::isNeverRemoved($record->objectType)) {
                    // The customer may already use the account: customer_delete, with its own checks.
                    $step['blocker'] = self::BLOCKER_ACCOUNT;
                    break;
                }
                $step = $this->shopRule($idShop, $object, $idEmployee, $step);
                $state = ObjectDiff::read($object, (array) $this->shop->fields($record->objectType));
                if (ObjectDiff::fingerprint($state) !== ($record->payload['fingerprint'] ?? null)) {
                    $step['conflicts'][] = ['reason' => 'edited_since_creation'];
                }
                // Phase 2: created on these shops; added to another one since, removing it would lose that.
                $created = self::shopsIn($record);
                if ([] !== $created && [] !== array_diff($this->shop->shopsOf($record->objectType, $record->objectId), $created)) {
                    $step['conflicts'][] = ['reason' => 'added_to_other_shops_since'];
                }
                if (null !== $set) {
                    // Changed by a later call (its links or stock included): deleting it would lose that work.
                    if ([] !== array_diff($this->store->laterChangesOf($idShop, [$record->objectRef()], $set->id), $settledSetIds)) {
                        $step['conflicts'][] = ['reason' => 'changed_by_later_change'];
                    }
                    // Given to products since (a feature value, a category, a brand): deleting it would
                    // take it off them, which no undo of theirs could give back.
                    $users = array_values(array_diff($this->shop->productsUsing($record->objectType, $record->objectId), self::productsOfSet($set)));
                    if ([] !== $users) {
                        $step['conflicts'][] = ['reason' => 'used_by_products_since', 'ids' => array_slice($users, 0, 20)];
                    }
                }
                break;

            case ChangeOperation::CONFIGURATION:
                [$key, $multilingual, $group, $shop] = self::configurationScope($record);
                $before = ConfigurationValue::fromArray($record->payload['before'] ?? null);
                $after = ConfigurationValue::fromArray($record->payload['after'] ?? null);
                $step['action'] = $before->exists ? 'restore_value' : 'remove_value';
                if (0 !== $shop && $shop !== $idShop) {
                    // Written for another shop during the call: undone from that shop only.
                    $step['blocker'] = self::BLOCKER_OTHER_SHOP;
                    break;
                }
                if (0 === $shop && null !== $idEmployee && !$this->shop->mayManageShops([], $idEmployee)) {
                    // A value every shop without its own inherits.
                    $step['blocker'] = self::BLOCKER_SHOPS;
                    break;
                }
                $step['fields'][] = ['field' => $key, 'id_lang' => null, 'now' => $this->shop->configurationValue($key, $multilingual, $group, $shop)->toArray()['value'], 'restored' => $before->toArray()['value']];
                if (!$this->shop->configurationValue($key, $multilingual, $group, $shop)->equals($after)) {
                    $step['conflicts'][] = ['reason' => 'value_changed_since', 'field' => $key];
                }
                break;

            case ChangeOperation::DELETE:
                $step['action'] = 'cannot_restore_deletion';
                $step['deletion_reason'] = ChangeSet::deletionReason($record);
                break;

            case ChangeOperation::DELETE_UNDOABLE:
                // --- Deletions that can be undone (phase 2) ---
                $step['action'] = 'recreate';
                $state = DeletionSnapshot::stateFor($record->payload, $idShop);
                foreach ($state['fields'] as $name => $value) {
                    $step['fields'][] = ['field' => $name, 'id_lang' => null, 'now' => null, 'restored' => $value];
                    if ($this->shop->valueTaken($record->objectType, $record->objectId, (string) $name, $value)) {
                        $step['conflicts'][] = ['reason' => 'value_taken_since', 'field' => (string) $name];
                    }
                }
                foreach ($state['lang'] as $name => $values) {
                    foreach ($values as $idLang => $value) {
                        $step['fields'][] = ['field' => $name, 'id_lang' => (int) $idLang, 'now' => null, 'restored' => $value];
                    }
                }
                $step['not_restored'] = DeletionSnapshot::notRestored($record->payload);
                // Recreated on every shop it was on: the employee must manage them all, as the create tools require.
                // No shop list (Meta, texts per shop, cart rules): the recreation writes every shop. Footer
                // link blocks it goes back into may be shown on any shop: every shop too.
                $shops = [] === (array) ($record->payload['link_blocks'] ?? []) ? DeletionSnapshot::shops($record->payload) : [];
                if (null !== $idEmployee && !$this->shop->mayManageShops($shops, $idEmployee)) {
                    $step['blocker'] = self::BLOCKER_SHOPS;
                }
                foreach ($this->shop->recreateConflicts($record->objectType, $record->objectId, $record->payload) as $conflict) {
                    $step['conflicts'][] = $conflict;
                }
                break;

            case ChangeOperation::PRODUCT_LINKS:
                // ---- Product links ----
                $kind = $record->linkKind();
                if ('' === $kind) {
                    $step['conflicts'][] = ['reason' => 'links_not_kept'];
                    break;
                }
                [$before, $after] = self::linksOf($record, $kind);
                $step['action'] = 'restore_links';
                // Categories, features and tags are global: the tools require every shop of the product
                // managed (CatalogWriter::productShops()), so does the undo. The carriers ticked are per
                // shop (product_carrier): only the shop of the change is written.
                $productShops = $this->shop->shopsOf('Product', $record->objectId);
                // Its shops themselves: the undo of a removal puts it back on this shop.
                if (ProductLinks::SHOPS !== $kind && [] !== $productShops && !in_array($idShop, $productShops, true)) {
                    $step['conflicts'][] = ['reason' => 'not_on_this_shop'];
                }
                $current = $this->shop->productLinks($record->objectId, $kind, $idShop);
                $written = match ($kind) {
                    ProductLinks::CARRIERS => [$idShop],
                    ProductLinks::SHOPS => self::shopsWritten($current, $before, $idShop),
                    default => $productShops,
                };
                if (null !== $idEmployee && !$this->shop->mayManageShops($written, $idEmployee)) {
                    $step['blocker'] = self::BLOCKER_SHOPS;
                }
                $step['fields'] = ProductLinks::changes($kind, $before, $after, (int) ($record->payload['id_lang'] ?? 0));
                if (null === $current) {
                    $step['conflicts'][] = ['reason' => 'deleted_since'];
                    break;
                }
                if (!ProductLinks::equals($kind, $current, $after)) {
                    $step['conflicts'][] = ['reason' => 'links_changed_since', 'field' => $kind];
                }
                if (ProductLinks::SHOPS === $kind) {
                    $writes = ProductLinks::shopWrites($current, $before);
                    if (in_array((int) $current['default'], $writes['remove'], true)) {
                        // PrestaShop never takes a product off its default shop.
                        $step['conflicts'][] = ['reason' => self::CONFLICT_DEFAULT_SHOP, 'field' => $kind];
                    }
                    foreach ($this->shopRemovalConflicts($record->objectId, $writes['remove']) as $reason) {
                        $step['conflicts'][] = ['reason' => $reason, 'field' => $kind];
                    }
                    if ([] !== $writes['add']) {
                        $step['not_restored'][] = self::NOT_RESTORED_SHOP_VALUES;
                    }
                }
                $missing = $this->shop->missingLinkTargets($kind, ProductLinks::targets($kind, $before));
                if ([] !== $missing) {
                    $step['conflicts'][] = ['reason' => 'link_target_deleted', 'field' => $kind, 'ids' => $missing];
                }
                break;
                // ---- end of product links ----
            case ChangeOperation::STOCK: // Stock (phase 2)
                $step = $this->planStock($record, $idEmployee, $step);
                break;

            case ChangeOperation::MODULE: // Modules (phase 2)
                $step = $this->planModule($record, $idEmployee, $step);
                break;

            case ChangeOperation::CARRIER: // ---- Carriers ----
                $step = $this->planCarrier($idShop, $record, $idEmployee, $step);
                break;

            case ChangeOperation::ROW_INSERT: // ---- Rows of module tables ----
            case ChangeOperation::ROW_UPDATE:
            case ChangeOperation::ROW_DELETE:
                $step = $this->planRow($idShop, $record, $idEmployee, $step, $set, $settledSetIds);
                break;
        }

        return $step;
    }

    /**
     * The multistore rule of the tools (ShopAuthority): an undo writes the shared columns of the
     * object, so the employee must manage every shop it belongs to, and it must still belong to the
     * shop of the change.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    private function shopRule(int $idShop, object $object, ?int $idEmployee, array $step): array
    {
        $class = get_class($object);
        $id = property_exists($object, 'id') ? (int) $object->id : 0;
        $shops = $this->shop->shopsOf($class, $id);
        if ([] !== $shops && !in_array($idShop, $shops, true)) {
            $step['conflicts'][] = ['reason' => 'not_on_this_shop'];

            return $step;
        }
        // The shops the forward tools would check ([] = every shop, for objects with no shop scope).
        if (null !== $idEmployee && !$this->shop->mayManageShops($this->shop->authorityShops($class, $id), $idEmployee)) {
            $step['blocker'] = self::BLOCKER_SHOPS;
        }

        return $step;
    }

    private function undo(int $idShop, ChangeRecord $record, ChangeRecording $recording, int $idEmployee): void
    {
        switch ($record->operation) {
            case ChangeOperation::UPDATE:
                $object = $this->shop->load($record->objectType, $record->objectId, $idShop);
                if (null === $object) {
                    throw new \RuntimeException(sprintf('%s %d no longer exists.', $record->objectType, $record->objectId));
                }
                $diff = self::diffOf($record);
                ObjectDiff::apply($object, $diff, ObjectDiff::BEFORE);
                if (!$this->shop->save($object, $idShop, ObjectDiff::fieldsToUpdate($diff))) {
                    throw new \RuntimeException(sprintf('%s %d could not be saved.', $record->objectType, $record->objectId));
                }
                break;

            case ChangeOperation::CREATE:
                $object = $this->shop->load($record->objectType, $record->objectId, $idShop);
                if (null === $object) {
                    break;
                }
                // Phase 2: removed from every shop it was created on (a recreated deletion, a brand
                // created on several shops), not only from the shop of the change.
                $created = self::shopsIn($record);
                $shops = array_values(array_intersect($this->shop->shopsOf($record->objectType, $record->objectId), $created));
                $deleted = [] === $created ? $this->shop->delete($object) : ([] === $shops || $this->shop->deleteFromShops($object, $shops, $idShop));
                if (!$deleted) {
                    throw new \RuntimeException(sprintf('%s %d could not be deleted.', $record->objectType, $record->objectId));
                }
                break;

            case ChangeOperation::CONFIGURATION:
                [$key, $multilingual, $group, $shop] = self::configurationScope($record);
                // Recorded by hand: removing a value runs no hook.
                $recording->configurationWillChange($key, $multilingual, $group, $shop);
                if (!$this->shop->restoreConfiguration($key, ConfigurationValue::fromArray($record->payload['before'] ?? null), $group, $shop)) {
                    throw new \RuntimeException(sprintf('Configuration %s could not be saved.', $key));
                }
                break;

            case ChangeOperation::DELETE:
                throw new \RuntimeException('A deletion cannot be undone.');

            case ChangeOperation::PRODUCT_LINKS:
                // ---- Product links ----
                $kind = $record->linkKind();
                if ('' === $kind) {
                    throw new \RuntimeException(sprintf('The links of product %d were not kept.', $record->objectId));
                }
                // Recorded by hand, as the configuration: so that the undo can be undone whatever writer runs.
                $recording->productLinksWillChange($record->objectId, $kind);
                if (!$this->shop->restoreProductLinks($record->objectId, $kind, self::linksOf($record, $kind)[0], $idShop)) {
                    throw new \RuntimeException(sprintf('The %s of product %d could not be put back.', $kind, $record->objectId));
                }
                break;
                // ---- end of product links ----

            case ChangeOperation::STOCK: // Stock (phase 2)
                $this->undoStock($record, $idEmployee);
                break;

            case ChangeOperation::MODULE: // Modules (phase 2)
                $this->undoModule($record);
                break;

            case ChangeOperation::CARRIER: // ---- Carriers ----
                // Applied to the version in use, as an edit: CarrierEditor reports it to the
                // recording itself, so this undo can be undone too.
                $this->shop->restoreCarrier($record->objectId, self::carrierSide($record, 'before'), self::carrierChanged($record), $idShop);
                break;

            case ChangeOperation::DELETE_UNDOABLE:
                // --- Deletions that can be undone (phase 2) ---
                // add() runs actionObjectAddAfter: the recreation is recorded as a creation, so the
                // undo of this undo deletes the object again.
                $this->shop->recreate($record->objectType, $record->objectId, $record->payload, $idShop);
                break;

            case ChangeOperation::ROW_INSERT: // ---- Rows of module tables ----
            case ChangeOperation::ROW_UPDATE:
            case ChangeOperation::ROW_DELETE:
                $this->undoRow($record, $recording);
                break;
        }
    }

    // ---- Rows of module tables ----

    /**
     * @param array<string, mixed> $step
     * @param list<int> $settledSetIds see preview()
     *
     * @return array<string, mixed>
     */
    private function planRow(int $idShop, ChangeRecord $record, ?int $idEmployee, array $step, ?ChangeSet $set, array $settledSetIds): array
    {
        $row = self::rowOf($record);
        if (null === $row) {
            $step['conflicts'][] = ['reason' => 'row_not_kept'];

            return $step;
        }
        [$table, $key] = $row;
        $current = $this->tableRows()->read($table, $key);
        $step['row'] = ['table' => $table, 'key' => $key];

        switch ($record->operation) {
            case ChangeOperation::ROW_UPDATE:
                if (null === $current) {
                    // Nothing to write: no shop to check, which would hide the reason.
                    $step['conflicts'][] = ['reason' => 'deleted_since'];

                    return $step;
                }
                $step['action'] = 'restore_fields';
                $columns = self::rowColumns($record);
                foreach ($columns as $column => $sides) {
                    $step['fields'][] = ['field' => $column, 'id_lang' => null, 'now' => $current[$column] ?? null, 'restored' => $sides[ObjectDiff::BEFORE]];
                }
                foreach (TableRow::conflicts($columns, $current) as $conflict) {
                    $step['conflicts'][] = ['reason' => 'field_changed_since'] + $conflict;
                }
                $restored = $current;
                foreach ($columns as $column => $sides) {
                    $restored[$column] = $sides[ObjectDiff::BEFORE];
                }
                $step = $this->uniqueRule($table, $key, $restored, array_keys($columns), $step);
                break;

            case ChangeOperation::ROW_INSERT:
                if (null === $current) {
                    // Already gone: nothing left to remove, so no shop to check either.
                    $step['action'] = 'already_removed';

                    return $step;
                }
                $step['action'] = 'delete';
                if (TableRow::fingerprint($current) !== ($record->payload['fingerprint'] ?? null)) {
                    $step['conflicts'][] = ['reason' => 'edited_since_creation'];
                }
                if (null !== $set && [] !== array_diff($this->store->laterChangesOf($idShop, [$record->objectRef()], $set->id), $settledSetIds)) {
                    $step['conflicts'][] = ['reason' => 'changed_by_later_change'];
                }
                break;

            case ChangeOperation::ROW_DELETE:
                $step['action'] = 'recreate';
                foreach (TableRow::values($record->payload['row'] ?? null) as $column => $value) {
                    $step['fields'][] = ['field' => $column, 'id_lang' => null, 'now' => null, 'restored' => $value];
                }
                if (null !== $current) {
                    // Inserted again since, with the same key: putting the old row back would need to replace it.
                    $step['conflicts'][] = ['reason' => DeletionPolicy::CONFLICT_EXISTS_AGAIN];
                } else {
                    $step = $this->uniqueRule($table, $key, TableRow::values($record->payload['row'] ?? null), null, $step);
                }
                break;
        }

        // As for an object: the shop of its id_shop column, every shop when it has none. Both the
        // shop of the row now and the shop it goes back to: a row moved between shops is written
        // back to the shop it left.
        $rows = [$current ?? TableRow::values($record->payload['row'] ?? null)];
        if (ChangeOperation::ROW_UPDATE === $record->operation && null !== $current) {
            $back = $current;
            foreach (self::rowColumns($record) as $column => $sides) {
                $back[$column] = $sides[ObjectDiff::BEFORE];
            }
            $rows[] = $back;
        }
        $shops = [];
        foreach ($rows as $row) {
            $shop = TableRow::shop($row);
            if (null === $shop) {
                $shops = [];
                break;
            }
            $shops[] = $shop;
        }
        if (null !== $idEmployee && !$this->shop->mayManageShops(array_values(array_unique($shops)), $idEmployee)) {
            $step['blocker'] = self::BLOCKER_SHOPS;
        }

        return $step;
    }

    /**
     * A value of a unique index put back, taken since by another row, would make the write fail
     * half way through the undo: reported as a conflict, as for an object.
     *
     * @param array<string, string> $key
     * @param array<string, string|null> $restored the row as the undo would leave it
     * @param list<string>|null $written the columns the undo writes, null for the whole row
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    private function uniqueRule(string $table, array $key, array $restored, ?array $written, array $step): array
    {
        foreach ($this->tableRows()->uniqueKeys($table) as $columns) {
            if (null !== $written && [] === array_intersect($columns, $written)) {
                continue;
            }
            $values = [];
            foreach ($columns as $column) {
                $value = $restored[$column] ?? null;
                if (null === $value) {
                    // NULL never collides in a unique index.
                    continue 2;
                }
                $values[$column] = $value;
            }
            $found = $this->tableRows()->keyOf($table, $values);
            if (null !== $found && $found !== $key) {
                $step['conflicts'][] = ['reason' => 'value_taken_since', 'field' => implode(', ', $columns)];
            }
        }

        return $step;
    }

    /**
     * Writes the row back as it was before the change. Reported to the recording of the undo first,
     * so that this undo can be undone too.
     */
    private function undoRow(ChangeRecord $record, ChangeRecording $recording): void
    {
        $row = self::rowOf($record);
        if (null === $row) {
            throw new \RuntimeException(sprintf('The row of %s %s was not kept.', $record->objectType, $record->label));
        }
        [$table, $key] = $row;
        $recording->rowWillChange($table, $key);
        $done = match ($record->operation) {
            ChangeOperation::ROW_UPDATE => $this->tableRows()->update($table, $key, array_map(
                static fn (array $sides): ?string => $sides[ObjectDiff::BEFORE],
                self::rowColumns($record)
            )),
            ChangeOperation::ROW_INSERT => null === $this->tableRows()->read($table, $key) || $this->tableRows()->delete($table, $key),
            default => $this->tableRows()->insert($table, TableRow::values($record->payload['row'] ?? null)),
        };
        if (!$done) {
            throw new \RuntimeException(sprintf('Row %s of table %s could not be put back.', $record->label, $table));
        }
    }

    /**
     * @return array{0: string, 1: array<string, string>}|null [table, key] of a row record
     */
    private static function rowOf(ChangeRecord $record): ?array
    {
        $table = $record->payload['table'] ?? null;
        $key = $record->payload['key'] ?? null;
        if (!is_string($table) || !TableRow::isTableName($table) || TableRow::type($table) !== $record->objectType || !is_array($key) || [] === $key) {
            return null;
        }
        $normalized = [];
        foreach ($key as $column => $value) {
            if (!is_string($column) || !TableRow::isColumnName($column) || !is_scalar($value)) {
                return null;
            }
            $normalized[$column] = (string) $value;
        }

        return [$table, $normalized];
    }

    /**
     * @return array<string, array{before: string|null, after: string|null}>
     */
    private static function rowColumns(ChangeRecord $record): array
    {
        $columns = [];
        foreach (is_array($record->payload['columns'] ?? null) ? $record->payload['columns'] : [] as $column => $sides) {
            if (is_string($column) && is_array($sides)) {
                $columns[$column] = [ObjectDiff::BEFORE => self::text($sides[ObjectDiff::BEFORE] ?? null), ObjectDiff::AFTER => self::text($sides[ObjectDiff::AFTER] ?? null)];
            }
        }

        return $columns;
    }

    private function tableRows(): TableRows
    {
        return $this->tableRows ??= new PrestaShopTableRows(\Db::getInstance());
    }

    // ---- end of rows ----

    // ---- Carriers ----

    /**
     * Undo of a carrier change: the settings before it, applied to the version in use now (it may be
     * a newer id_carrier). Conflict when one of the settings changed has moved since.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    private function planCarrier(int $idShop, ChangeRecord $record, ?int $idEmployee, array $step): array
    {
        $step['action'] = 'restore_carrier';
        $before = self::carrierSide($record, 'before');
        $after = self::carrierSide($record, 'after');
        $current = $this->shop->carrierState($record->objectId, $idShop);
        if (null === $current) {
            $step['conflicts'][] = ['reason' => 'deleted_since'];

            return $step;
        }
        $changed = self::carrierChanged($record);
        foreach ($changed as $key) {
            $step['fields'][] = [
                'field' => $key,
                'id_lang' => null,
                'now' => CarrierState::display($key, $current[$key] ?? null),
                'restored' => CarrierState::display($key, $before[$key] ?? null),
            ];
        }
        foreach (CarrierState::changedKeys(CarrierState::with($current, CarrierState::only($after, $changed)), $current) as $key) {
            $step['conflicts'][] = ['reason' => 'field_changed_since', 'field' => $key];
        }
        // As any edit: on PrestaShop 8, or when orders use the version in use, the undo copies it.
        $live = (int) ($current['id_carrier'] ?? 0);
        $step['carrier'] = [
            'id_carrier_now' => $live,
            'creates_new_version' => $this->shop->carrierRestoreCopies($record->objectId, $changed),
        ];
        $step['carrier']['note'] = $step['carrier']['creates_new_version']
            ? sprintf('The undo will create a new version of this carrier (a new id_carrier after %d, as the back office does); id_carrier %d stays for the orders placed with it.', $live, $live)
            : sprintf('The undo updates carrier %d in place.', $live);
        $shops = is_array($current['shops'] ?? null) ? array_map('intval', $current['shops']) : [];
        if ([] !== $shops && !in_array($idShop, $shops, true)) {
            $step['conflicts'][] = ['reason' => 'not_on_this_shop'];

            return $step;
        }
        // The settings of a carrier are shared by its shops: the carrier tools require them all managed.
        if (null !== $idEmployee && !$this->shop->mayManageShops($shops, $idEmployee)) {
            $step['blocker'] = self::BLOCKER_SHOPS;
        }

        return $step;
    }

    /**
     * The settings the change touched: the undo previews and puts back these only.
     *
     * @return list<string>
     */
    private static function carrierChanged(ChangeRecord $record): array
    {
        return array_values(array_filter(
            is_array($record->payload['changed'] ?? null) ? $record->payload['changed'] : [],
            static fn (mixed $key): bool => is_string($key) && in_array($key, CarrierState::SETTINGS, true)
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private static function carrierSide(ChangeRecord $record, string $side): array
    {
        return CarrierState::normalize(is_array($record->payload[$side] ?? null) ? $record->payload[$side] : []);
    }

    // ---- end of carriers ----

    // ---- Product links ----

    /**
     * Shops an undo of a change of the product's shops writes: those it is taken off or added to again,
     * and the shop whose values an add copies (ProductLinks::shopSource()), as catalog_add_products_to_shop
     * requires both.
     *
     * @param array<string, mixed>|null $current normalized, null when the product is gone
     * @param array<string, mixed> $before normalized
     *
     * @return list<int>
     */
    private static function shopsWritten(?array $current, array $before, int $idShop): array
    {
        if (null === $current) {
            return [$idShop];
        }
        $writes = ProductLinks::shopWrites($current, $before);
        $shops = array_merge([$idShop], $writes['remove'], $writes['add']);
        $source = ProductLinks::shopSource($current);
        if ([] !== $writes['add'] && $source > 0) {
            $shops[] = $source;
        }
        $shops = array_values(array_unique($shops));
        sort($shops);

        return $shops;
    }

    /**
     * What stops the undo taking the product off these shops, found before it starts: thrown halfway,
     * the records undone before it would stay undone. Its default shop is checked apart, and its last
     * shop never stops it: the undo adds the product back to its other shops first.
     *
     * @param list<int> $shops shops the undo takes the product off
     *
     * @return list<string> the conflict reasons
     */
    private function shopRemovalConflicts(int $idProduct, array $shops): array
    {
        $reasons = [];
        foreach ($shops as $shop) {
            $reasons[] = match ($this->shop->shopRemovalRefusal($idProduct, $shop)) {
                ProductShopPlan::SKIP_MULTISTORE_OFF => self::CONFLICT_MULTISTORE_OFF,
                ProductShopPlan::SKIP_ADVANCED_STOCK => self::CONFLICT_ADVANCED_STOCK,
                default => null,
            };
        }

        return array_values(array_unique(array_filter($reasons)));
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} the links before and after the change
     */
    private static function linksOf(ChangeRecord $record, string $kind): array
    {
        return [
            ProductLinks::normalize($kind, is_array($record->payload['before'] ?? null) ? $record->payload['before'] : []),
            ProductLinks::normalize($kind, is_array($record->payload['after'] ?? null) ? $record->payload['after'] : []),
        ];
    }

    // ---- end of product links ----

    // Stock (phase 2) ---------------------------------------------------------------------------

    /**
     * @param array{type: string, id: int, label: string, operation: string, action: string, fields: list<array<string, mixed>>, conflicts: list<array<string, mixed>>} $step
     *
     * @return array{type: string, id: int, label: string, operation: string, action: string, fields: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, blocker?: string}
     */
    private function planStock(ChangeRecord $record, ?int $idEmployee, array $step): array
    {
        [$idProduct, $idProductAttribute, $idShop, $delta] = self::stockLine($record);
        $step['stock'] = ['product_id' => $idProduct, 'combination_id' => $idProductAttribute, 'id_shop' => $idShop, 'delta' => $delta];
        $now = $this->stock()->quantity($idProduct, $idProductAttribute, $idShop);
        if (null === $now) {
            $step['conflicts'][] = ['reason' => 'deleted_since'];

            return $step;
        }
        // No check on the quantity itself: orders moved it since, and the opposite movement keeps them.
        $step['action'] = 'stock_movement';
        $step['stock']['movement'] = -$delta;
        $step['fields'][] = ['field' => 'quantity', 'id_lang' => null, 'now' => $now, 'restored' => $now - $delta];
        if ([] !== (array) ($record->payload['packs_lowered'] ?? [])) {
            // The core lowered packs holding this product; it raises them on no movement.
            $step['not_restored'][] = 'packs_lowered';
            $step['stock']['packs_not_raised'] = array_values(array_map('intval', (array) $record->payload['packs_lowered']));
        }
        $shared = $this->stock()->sharedWith($idShop);
        if ([] !== $shared) {
            $step['stock']['shared_with_shops'] = $shared;
        }
        $refusal = $this->stock()->refusal($idProduct, $idProductAttribute, $idShop);
        if (null !== $refusal) {
            $step['conflicts'][] = ['reason' => $refusal];
            $step['blocker'] = $refusal;
        } elseif (null !== $idEmployee && !$this->stock()->mayMove($idShop, $idEmployee)) {
            $step['conflicts'][] = ['reason' => self::BLOCKER_STOCK_SHOPS];
            $step['blocker'] = self::BLOCKER_STOCK_SHOPS;
        }

        return $step;
    }

    private function undoStock(ChangeRecord $record, int $idEmployee): void
    {
        // The core moves the total of the combinations and the pack items with this line, as it did for the change.
        [$idProduct, $idProductAttribute, $idShop, $delta] = self::stockLine($record);
        if (null === $this->stock()->quantity($idProduct, $idProductAttribute, $idShop)) {
            throw new \RuntimeException(sprintf('Product %d (combination %d) no longer exists.', $idProduct, $idProductAttribute));
        }
        if (!$this->stock()->move($idProduct, $idProductAttribute, -$delta, $idShop, $idEmployee)) {
            // The quantity moved back: only its trace in the Movements tab is missing (StockGateway logged why).
            $this->logger->warning(sprintf('History: the stock of product %d was put back without its stock movement.', $idProduct), [
                'id_product' => $idProduct,
                'id_product_attribute' => $idProductAttribute,
                'id_shop' => $idShop,
                'delta' => -$delta,
            ], $idEmployee);
        }
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int} [id_product, id_product_attribute, id_shop, delta]
     */
    private static function stockLine(ChangeRecord $record): array
    {
        return [
            (int) ($record->payload['id_product'] ?? 0),
            (int) ($record->payload['id_product_attribute'] ?? 0),
            (int) ($record->payload['id_shop'] ?? 0),
            (int) ($record->payload['delta'] ?? 0),
        ];
    }

    private function stock(): StockLedger
    {
        return $this->stock ??= new PrestaShopStockLedger(new StockRepository(\Db::getInstance()), new StockGateway($this->logger));
    }

    // Modules (phase 2) -------------------------------------------------------------------------

    /**
     * @param array{type: string, id: int, label: string, operation: string, action: string, fields: list<array<string, mixed>>, conflicts: list<array<string, mixed>>} $step
     *
     * @return array{type: string, id: int, label: string, operation: string, action: string, fields: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, blocker?: string}
     */
    private function planModule(ChangeRecord $record, ?int $idEmployee, array $step): array
    {
        [$name, $before, $after] = self::moduleStates($record);
        try {
            $enabled = $this->modules()->enabledShops($name);
            $impact = in_array(false, $before, true) ? $this->modules()->disablingImpact($name) : [];
            $overrides = null === $enabled ? [] : $this->modules()->overrides($name);
        } catch (\Throwable $e) {
            // Files gone from /modules, or a module that no longer loads: nothing can switch it.
            $this->logger->warning(sprintf('History: module %s could not be read for an undo: %s', $name, $e->getMessage()), ['module' => $name]);
            $enabled = null;
            $impact = $overrides = [];
        }
        if (null === $enabled) {
            $step['conflicts'][] = ['reason' => 'deleted_since'];

            return $step;
        }
        $step['action'] = 'switch_module';
        foreach ($after as $idShop => $active) {
            $now = in_array($idShop, $enabled, true);
            $step['fields'][] = ['field' => 'active', 'id_shop' => $idShop, 'id_lang' => null, 'now' => $now ? '1' : '0', 'restored' => ($before[$idShop] ?? !$active) ? '1' : '0'];
            if ($now !== $active) {
                $step['conflicts'][] = ['reason' => 'field_changed_since', 'field' => 'active', 'id_shop' => $idShop, 'id_lang' => null, 'expected' => $active ? '1' : '0', 'current' => $now ? '1' : '0'];
            }
        }

        $reason = self::moduleRefusal($name, $before, $enabled, $impact, $overrides);
        if (null !== $reason) {
            $step['conflicts'][] = ['reason' => $reason, 'field' => $name];
            $step['blocker'] = self::BLOCKER_USE_MODULE_TOOL;
        } elseif (null !== $idEmployee && !$this->modules()->mayManage($name, array_keys($before), $idEmployee)) {
            $step['conflicts'][] = ['reason' => self::BLOCKER_MODULE_NOT_ALLOWED, 'field' => $name];
            $step['blocker'] = self::BLOCKER_MODULE_NOT_ALLOWED;
        }

        return $step;
    }

    /**
     * The rules of module_set_active that need a confirmation, or that only the back office can
     * follow: an undo never lifts them.
     *
     * @param array<int, bool> $before state each shop goes back to
     * @param list<int> $enabled shops where the module runs now
     * @param list<string> $impact
     * @param list<string> $overrides
     */
    private static function moduleRefusal(string $name, array $before, array $enabled, array $impact, array $overrides): ?string
    {
        $toDisable = array_keys(array_filter($before, static fn (bool $active): bool => !$active));
        $toEnable = array_keys(array_filter($before));
        if ([] !== $toDisable) {
            if (ModuleImpact::SELF === $name) {
                return self::MODULE_SELF;
            }
            if ([] !== $impact) {
                return self::MODULE_IMPACT;
            }
            // Disabling removes the overrides for every shop: refused while other shops keep the module.
            if ([] !== $overrides && [] !== array_diff($enabled, $toDisable)) {
                return self::MODULE_OVERRIDES;
            }
        }
        // Enabling installs the overrides, which only the back office can check.
        if ([] !== $toEnable && [] !== $overrides) {
            return self::MODULE_OVERRIDES;
        }

        return null;
    }

    private function undoModule(ChangeRecord $record): void
    {
        [$name, $before] = self::moduleStates($record);
        $enabled = $this->modules()->enabledShops($name);
        if (null === $enabled) {
            throw new \RuntimeException(sprintf('Module %s is no longer installed.', $name));
        }
        // Only the shops not yet in their old state: the same call may hold several switches.
        $toDisable = [];
        $toEnable = [];
        foreach ($before as $idShop => $active) {
            if ($active !== in_array($idShop, $enabled, true)) {
                if ($active) {
                    $toEnable[] = $idShop;
                } else {
                    $toDisable[] = $idShop;
                }
            }
        }
        if ([] !== $toDisable) {
            $this->modules()->switch($name, false, $toDisable);
        }
        if ([] !== $toEnable) {
            $this->modules()->switch($name, true, $toEnable);
        }
    }

    /**
     * @return array{0: string, 1: array<int, bool>, 2: array<int, bool>} [name, active before, active after], by shop
     */
    private static function moduleStates(ChangeRecord $record): array
    {
        $states = [];
        foreach (['active_before', 'active_after'] as $side) {
            $states[$side] = [];
            foreach (is_array($record->payload[$side] ?? null) ? $record->payload[$side] : [] as $idShop => $active) {
                $states[$side][(int) $idShop] = (bool) $active;
            }
        }

        return [(string) ($record->payload['name'] ?? $record->label), $states['active_before'], $states['active_after']];
    }

    private function modules(): ModuleStates
    {
        if (null === $this->modules) {
            $repository = new ModuleRepository(\Db::getInstance());
            $this->modules = new PrestaShopModuleStates($repository, new ModuleSwitcher(new CacheClearer($this->logger), $this->logger, $repository), $this->logger);
        }

        return $this->modules;
    }

    /**
     * Products created or relinked by the set itself: their links go with the undo.
     *
     * @return list<int>
     */
    private static function productsOfSet(ChangeSet $set): array
    {
        $ids = [];
        foreach ($set->records as $record) {
            if (ChangeOperation::PRODUCT_LINKS === $record->operation
                || (ChangeOperation::CREATE === $record->operation && 'Product' === $record->objectType)
            ) {
                $ids[] = $record->objectId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Shops a creation was recorded on (phase 2); [] for a class not per shop, or an older entry.
     *
     * @return list<int>
     */
    private static function shopsIn(ChangeRecord $record): array
    {
        return array_values(array_map('intval', array_filter(is_array($record->payload['shops'] ?? null) ? $record->payload['shops'] : [], 'is_numeric')));
    }

    /**
     * @return array{fields: array<string, array{before: string|null, after: string|null}>, lang: array<string, array<int, array{before: string|null, after: string|null}>>}
     */
    private static function diffOf(ChangeRecord $record): array
    {
        $diff = ['fields' => [], 'lang' => []];
        foreach (is_array($record->payload['fields'] ?? null) ? $record->payload['fields'] : [] as $name => $sides) {
            if (is_array($sides)) {
                $diff['fields'][(string) $name] = [ObjectDiff::BEFORE => self::text($sides[ObjectDiff::BEFORE] ?? null), ObjectDiff::AFTER => self::text($sides[ObjectDiff::AFTER] ?? null)];
            }
        }
        foreach (is_array($record->payload['lang'] ?? null) ? $record->payload['lang'] : [] as $name => $values) {
            foreach (is_array($values) ? $values : [] as $idLang => $sides) {
                if (is_array($sides)) {
                    $diff['lang'][(string) $name][(int) $idLang] = [ObjectDiff::BEFORE => self::text($sides[ObjectDiff::BEFORE] ?? null), ObjectDiff::AFTER => self::text($sides[ObjectDiff::AFTER] ?? null)];
                }
            }
        }

        return $diff;
    }

    /**
     * @return array{0: string, 1: bool, 2: int, 3: int}
     */
    private static function configurationScope(ChangeRecord $record): array
    {
        return [
            (string) ($record->configurationKey ?? $record->label),
            !empty($record->payload['multilingual']),
            (int) ($record->payload['id_shop_group'] ?? 0),
            (int) ($record->payload['id_shop'] ?? 0),
        ];
    }

    private static function text(mixed $value): ?string
    {
        return null === $value ? null : (is_scalar($value) ? (string) $value : null);
    }
}
