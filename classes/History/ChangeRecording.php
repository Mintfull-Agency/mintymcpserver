<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Shipping\CarrierState;

/**
 * What one tool call changes, collected while it runs.
 *
 * The module hooks (actionObjectUpdateBefore, actionObjectAddAfter, actionObjectDeleteBefore,
 * actionConfigurationUpdateValueBefore) report each write here: the state BEFORE is read from the
 * database at the first write of each object, the state AFTER once the call is over. Only the
 * fields that changed are kept.
 *
 * The links of a product (categories, tags, related products, features, carriers) are written by SQL or by
 * static core helpers, which run no hook: the module's writers report them with
 * productLinksWillChange() before they write, and so do the writers that update product fields by
 * SQL with objectIdWillChange().
 * Two kinds of writes are recorded differently (phase 2):
 * - stock: the StockAvailable lines written by the call are kept as the quantity they moved by
 *   (ChangeOperation::STOCK), since a stock is undone by the opposite movement, not by writing the
 *   old quantity back over the sales made since. StockGateway names the line it moves
 *   (stockWillMove()): the other lines written by the same call moved because of it (total of
 *   the combinations, pack items), move back with it, and are not recorded;
 * - modules: enabling or disabling a module is not an ObjectModel write, so ModuleSwitcher reports
 *   it by hand (moduleWillSwitch() and moduleSwitched()).
 *
 * Extension tools report their SQL writes through SqlWrites: a row of a table of their module
 * (rowWillChange(), rowInserted()), or an ObjectModel whose tables they write by SQL
 * (objectIdWillChange()). Objects and rows are recorded in the order of their first write, so that
 * an undo, which goes from the last record to the first, puts back a row written both ways in the
 * right order.
 */
final class ChangeRecording
{
    /** Beyond this, the call is recorded as too large to be undone (bulk edits of a whole catalog). */
    public const MAX_OBJECTS = 500;

    /**
     * Written as a side effect of any call, or holding secrets: never part of a change.
     */
    private const IGNORED_CLASSES = [
        'Configuration',
        'Connection',
        'ConnectionsSource',
        'CustomerSession',
        'Employee',
        'EmployeeSession',
        'Guest',
        'PrestaShopLogger',
        'StockMvt',
        // Tags are recorded by name in the links of the products (ProductLinks::TAGS) and recreated
        // from their names on undo: deleting a Tag created by the call would also untag the
        // products tagged with it since.
        'Tag',
    ];

    private const OWN_MODULE = 'mintymcpserver';

    /** Internal settings of this module: never changed, nor put back, by a tool. */
    private const IGNORED_KEY_PREFIX = 'MINTYMCPSERVER_';
    private const TRACKED_KEY_PREFIX = 'MINTYMCPSERVER_TRANSLATION_';

    /**
     * Flags PrestaShop sets as a side effect (a specific price or a cart rule turns its feature on,
     * CCC bumps its version): putting them back would break other objects, not undo the merchant's work.
     */
    private const SIDE_EFFECT_KEYS = '/^PS_[A-Z0-9_]*_FEATURE_ACTIVE$|^PS_CCC(JS|CSS)_VERSION$/i';

    /**
     * Keys that look like credentials (modules store API keys, tokens and passwords in the
     * configuration, sometimes from a hook of a recorded call): never kept, shown nor put back.
     * SK only after CLIENT, LIVE or TEST: alone, it is also the ISO code of Slovakia (MYCARRIER_FEE_SK).
     */
    private const SECRET_KEYS = '/PASSW|PWD|(^|_)PASS(_|$)|PASSPHRASE|SECRET|TOKEN|PRIVATE|PRIVKEY|CREDENTIAL|API_?KEY|ACCESS_?KEY|AUTH_?KEY|HMAC|SIGNATURE|CERT|SALT|BEARER|JWT|WEBHOOK|LICEN[CS]E|(CLIENT|LIVE|TEST)_SK(_|$)|(^|_)KEY(_|$)/i';

    /**
     * @var array<string, array{operation: ChangeOperation, class: string, id: int, before: array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>}|null, label: string, owner: string, snapshot?: array<string, mixed>, reason?: string|null}>
     */
    private array $objects = [];

    /**
     * @var array<string, array{key: string, multilingual: bool, group: int, shop: int, before: ConfigurationValue}>
     */
    private array $configuration = [];

    // ---- Product links ----
    /**
     * @var array<string, array{id: int, kind: string, before: array<string, mixed>}> by "id_product:kind"
     */
    private array $links = [];
    // ---- end of product links ----

    // ---- Rows of module tables (SqlWrites) ----
    /**
     * Rows reported by the extension tool, by TableRow::ref(): the row before the call, null when the
     * call inserted it.
     *
     * @var array<string, array{table: string, key: array<string, string>, before: array<string, string|null>|null}>
     */
    private array $rows = [];

    /**
     * Objects ("o:" ref) and rows ("r:" ref) in the order of their first write.
     *
     * @var array<string, true>
     */
    private array $order = [];
    // ---- end of rows ----

    private bool $truncated = false;

    /** @var list<string> refs of the customers deleted during the call ("Customer:N"), erased from the history (GDPR) */
    private array $erased = [];

    /** Why the recorded set must not be undone even if each object looks fine (ChangeSet::NOTE_*). */
    private ?string $note = null;
    // Stock (phase 2) ---------------------------------------------------------------------------
    private const STOCK_CLASS = 'StockAvailable';

    /**
     * @var array<string, array{class: string, id: int, id_product: int, id_product_attribute: int, before: int, label: string}>
     */
    private array $stock = [];

    /**
     * Lines StockGateway moved on purpose, by "id_product:id_product_attribute" => id_shop.
     *
     * @var array<string, int>
     */
    private array $stockMoves = [];

    // Modules (phase 2) -------------------------------------------------------------------------
    /**
     * @var array<string, array{name: string, id: int, before: list<int>, after: list<int>|null}>
     */
    private array $modules = [];

    // ---- Carriers ----
    /**
     * Carriers reported by CarrierEditor, by id_reference: the settings of the version in use before the call.
     *
     * @var array<int, array{reference: int, before: array<string, mixed>}>
     */
    private array $carriers = [];

    /**
     * Classes (short names) a writer of the call reports itself, as one change of its own
     * (CarrierEditor::SELF_REPORTED): their ObjectModel writes are not recorded one by one.
     *
     * @var list<string>
     */
    private array $selfReported = [];

    /**
     * Configuration keys written by the core as a side effect of a write reported otherwise (the
     * default carrier follows a new carrier version): not recorded during this call.
     *
     * @var list<string>
     */
    private array $ignoredKeys = [];
    // ---- end of carriers ----

    /**
     * @param list<string> $tables module tables the tool declared (ToolDefinition::$tables): the only
     *                             ones SqlWrites accepts rows of during this call
     * @param TableRows|null $tableRows null: the PrestaShop one, built on first use
     */
    public function __construct(
        public readonly string $tool,
        public readonly int $idShop,
        public readonly int $idLang,
        private readonly ShopObjects $shop,
        private readonly array $tables = [],
        private ?TableRows $tableRows = null,
    ) {
    }

    public function objectWillChange(object $object): void
    {
        $tracked = $this->track($object);
        if (null === $tracked || isset($this->objects[$tracked['ref']])) {
            // Already known: its state before the call was read at its first write.
            return;
        }
        if (!$this->hasRoom()) {
            return;
        }
        $shops = property_exists($object, 'id_shop_list') && is_array($object->id_shop_list) ? array_map('intval', $object->id_shop_list) : [];
        if ([] !== array_diff($shops, [$this->idShop])) {
            // Written for other shops too: only the values of this shop are compared and put back.
            $this->note ??= ChangeSet::NOTE_MULTISHOP;
        }
        if ($this->isStockLine($tracked['class'])) {
            $this->stockLineWillChange($tracked['class'], $tracked['id'], null);

            return;
        }
        $current = $this->shop->load($tracked['class'], $tracked['id'], $this->idShop);
        if (null === $current) {
            return;
        }
        $fields = (array) $this->shop->fields($tracked['class']);
        $this->order['o:' . $tracked['ref']] = true;
        $this->objects[$tracked['ref']] = [
            'operation' => ChangeOperation::UPDATE,
            'class' => $tracked['class'],
            'id' => $tracked['id'],
            'before' => ObjectDiff::read($current, $fields),
            'label' => $this->shop->label($current, $this->idLang),
            'owner' => self::ownerOf($current),
        ];
    }

    public function objectCreated(object $object): void
    {
        if ($object instanceof \FeatureValue && !empty($object->custom)) {
            // A custom value belongs to one product: recorded with the features of that product
            // (ProductLinks), which recreate it on undo and drop it as an orphan. As a creation of
            // its own, it would need features.delete, a right catalog_set_product_features does not.
            return;
        }
        $tracked = $this->track($object);
        if (null === $tracked || isset($this->objects[$tracked['ref']]) || !$this->hasRoom()) {
            return;
        }
        if ($this->isStockLine($tracked['class'])) {
            // A line PrestaShop creates while it moves a stock (no line yet for that product):
            // it held nothing before the call.
            $this->stockLineWillChange($tracked['class'], $tracked['id'], 0);

            return;
        }
        $this->order['o:' . $tracked['ref']] = true;
        $this->objects[$tracked['ref']] = [
            'operation' => ChangeOperation::CREATE,
            'class' => $tracked['class'],
            'id' => $tracked['id'],
            'before' => null,
            'label' => $this->shop->label($object, $this->idLang),
            'owner' => self::ownerOf($object),
        ];
    }

    public function objectWillBeDeleted(object $object): void
    {
        $tracked = $this->track($object);
        if (null === $tracked) {
            return;
        }
        // A stock line deleted by the call is a deletion, whatever it moved before.
        unset($this->stock[$tracked['ref']]);
        $known = $this->objects[$tracked['ref']] ?? null;
        if (null !== $known && ChangeOperation::CREATE === $known['operation']) {
            // Created and deleted by the same call: nothing left to undo.
            unset($this->objects[$tracked['ref']]);

            return;
        }
        if (null === $known && !$this->hasRoom()) {
            return;
        }
        $entry = [
            'operation' => ChangeOperation::DELETE,
            'class' => $tracked['class'],
            'id' => $tracked['id'],
            'before' => null,
            'label' => $known['label'] ?? $this->shop->label($object, $this->idLang),
            'owner' => $known['owner'] ?? self::ownerOf($object),
        ];

        // --- Deletions that can be undone (phase 2): the full state, read before the rows go ---
        $capture = $this->shop->snapshot($object, $this->idShop);
        if (null !== $capture['snapshot']) {
            $snapshot = $capture['snapshot'];
            if (null !== $known && null !== $known['before']) {
                // Updated earlier in the same call: the undo gives back the state before the call.
                $snapshot = DeletionSnapshot::withStateBefore($snapshot, $this->idShop, $known['before'], (array) $this->shop->fields($tracked['class']));
            }
            $entry['operation'] = ChangeOperation::DELETE_UNDOABLE;
            $entry['snapshot'] = $snapshot;
        } else {
            $entry['reason'] = $capture['reason'];
        }

        $this->order['o:' . $tracked['ref']] = true;
        $this->objects[$tracked['ref']] = $entry;
    }

    /**
     * Whether a configuration key looks like a credential. Cheap: lets the caller find the writing
     * module (a debug_backtrace()) only for these keys.
     */
    public static function isSecretKey(string $key): bool
    {
        return 1 === preg_match(self::SECRET_KEYS, $key);
    }

    /**
     * @param string|null $writtenBy technical name of the module that wrote the key from one of its
     *                               hooks (ConfigurationWriter::hookedModuleOf()), null when unknown,
     *                               the core alone or a tool's own write
     */
    public function configurationWillChange(string $key, bool $multilingual, ?int $idShopGroup, ?int $idShop, ?string $writtenBy = null): void
    {
        $upper = strtoupper($key);
        if ((str_starts_with($upper, self::IGNORED_KEY_PREFIX) && !str_starts_with($upper, self::TRACKED_KEY_PREFIX))
            || 1 === preg_match(self::SIDE_EFFECT_KEYS, $key)
            || in_array($upper, $this->ignoredKeys, true)
        ) {
            return;
        }
        if (self::isSecretKey($key)) {
            if (null !== $writtenBy && self::OWN_MODULE !== strtolower($writtenBy)
                && str_starts_with($upper, strtoupper($writtenBy) . '_')
            ) {
                // Another module refreshing its own credential from a hook of the tool's write
                // (ps_accounts renews PS_ACCOUNTS_ACCESS_TOKEN): its business, not the merchant's
                // change, and an undo must leave the new token as it is. Neither kept nor a
                // blocker. Only a key named after the module: a hook writing the credential of
                // another module (or of the core) still blocks the undo.
                return;
            }
            // Never kept: an undo of the rest of the call would leave this value as it is now,
            // without saying so. The call is listed, not undone.
            $this->markIncomplete();

            return;
        }
        [$group, $shop] = $this->shop->configurationScope($idShopGroup, $idShop);
        $ref = $key . ':' . $group . ':' . $shop;
        if (isset($this->configuration[$ref]) || !$this->hasRoom()) {
            return;
        }
        $this->configuration[$ref] = [
            'key' => $key,
            'multilingual' => $multilingual,
            'group' => $group,
            'shop' => $shop,
            'before' => $this->shop->configurationValue($key, $multilingual, $group, $shop),
        ];
    }

    // ---- Product links ----

    /**
     * Called by the writers of product links BEFORE they write: the links of that kind are read
     * once, at the first call for the product, and compared with the links at the end of the call.
     *
     * @param string $kind ProductLinks::KINDS
     */
    public function productLinksWillChange(int $idProduct, string $kind): void
    {
        if ($idProduct <= 0 || !ProductLinks::isKind($kind)) {
            return;
        }
        $ref = $idProduct . ':' . $kind;
        if (isset($this->links[$ref]) || !$this->hasRoom()) {
            return;
        }
        $before = $this->shop->productLinks($idProduct, $kind, $this->idShop);
        if (null === $before) {
            return;
        }
        $this->links[$ref] = ['id' => $idProduct, 'kind' => $kind, 'before' => ProductLinks::normalize($kind, $before)];
    }

    /**
     * For the writers that update fields of an object by SQL (bulk main category, bulk on/off, and
     * extensions through SqlWrites): no hook runs, so they report the object here, by id, before they
     * write.
     *
     * @return bool false when the object cannot be recorded (no such object, or a class the history
     *              does not follow): the write would be left out of the undo
     */
    public function objectIdWillChange(string $class, int $id): bool
    {
        $ref = $class . ':' . $id;
        if ($id <= 0 || null === $this->shop->fields($class)) {
            return false;
        }
        if (isset($this->objects[$ref])) {
            return true;
        }
        if ($this->isStockLine($class)) {
            // A quantity is undone as a movement, never written back (stockLineWillChange()).
            $this->stockLineWillChange($class, $id, null);

            return true;
        }
        // Room first: a bulk write over the limit costs no load per object (the set is truncated).
        if (!$this->hasRoom()) {
            return true;
        }
        $current = $this->shop->load($class, $id, $this->idShop);
        $tracked = null === $current ? null : $this->track($current);
        if (null === $current || null === $tracked) {
            return false;
        }
        if (isset($this->objects[$tracked['ref']])) {
            return true;
        }
        // As objectWillChange(), without loading the object a second time.
        $this->order['o:' . $tracked['ref']] = true;
        $this->objects[$tracked['ref']] = [
            'operation' => ChangeOperation::UPDATE,
            'class' => $tracked['class'],
            'id' => $tracked['id'],
            'before' => ObjectDiff::read($current, (array) $this->shop->fields($tracked['class'])),
            'label' => $this->shop->label($current, $this->idLang),
            'owner' => self::ownerOf($current),
        ];

        return true;
    }

    // ---- end of product links ----

    // ---- Rows of module tables (SqlWrites) ----

    /**
     * Whether the tool declared this table (ToolDefinition::$tables): SqlWrites refuses the others.
     */
    public function writesTable(string $table): bool
    {
        return in_array($table, $this->tables, true);
    }

    /**
     * Whether a hook may write this table during the call: a table another extension tool declared.
     * Its writes are not recorded, as every write a hook of another module makes.
     */
    public function ignoresTable(string $table): bool
    {
        return !$this->writesTable($table) && DeclaredTables::has($table);
    }

    /**
     * Called BEFORE a row is updated or deleted by SQL (and by the undo, before it writes a row back):
     * the row is read once, at the first call for it, and compared with the row at the end of the call.
     * A row missing now is recorded as inserted by the call.
     *
     * @param array<mixed> $key the primary key of the row, [column => value]
     *
     * @throws \InvalidArgumentException when the table does not exist or the key is not its primary key
     */
    public function rowWillChange(string $table, array $key): void
    {
        $this->trackRow($table, $key, true);
    }

    /**
     * Called AFTER a row was inserted by SQL, with the key it got (auto-increment included): the
     * undo deletes it. Only for a row that did not exist before the call.
     *
     * @param array<mixed> $key
     *
     * @throws \InvalidArgumentException when the table does not exist or the key is not its primary key
     */
    public function rowInserted(string $table, array $key): void
    {
        $this->trackRow($table, $key, false);
    }

    /**
     * @param array<mixed> $key
     */
    private function trackRow(string $table, array $key, bool $readBefore): void
    {
        $primary = TableRow::isTableName($table) ? $this->tableRows()->primaryKey($table) : null;
        if (null === $primary) {
            throw new \InvalidArgumentException(sprintf('Table "%s" does not exist or has no primary key.', $table));
        }
        $secret = TableRow::secretKeyColumns($primary);
        if ([] !== $secret) {
            // The key is stored in clear in the history, which never keeps a credential.
            throw new \InvalidArgumentException(sprintf('Table "%s" cannot be recorded: its primary key holds %s, which looks like a credential.', $table, implode(', ', $secret)));
        }
        $normalized = TableRow::key($key, $primary);
        if (null === $normalized) {
            throw new \InvalidArgumentException(sprintf('The key of a row of table "%s" must give its primary key (%s), each column an integer or a non-empty UTF-8 string.', $table, implode(', ', $primary)));
        }
        $ref = TableRow::ref($table, $normalized);
        if (isset($this->rows[$ref]) || !$this->hasRoom()) {
            // Already known: its state before the call was read at its first write.
            return;
        }
        $this->order['r:' . $ref] = true;
        $this->rows[$ref] = [
            'table' => $table,
            'key' => $normalized,
            'before' => $readBefore ? $this->tableRows()->read($table, $normalized) : null,
        ];
    }

    private function tableRows(): TableRows
    {
        return $this->tableRows ??= new PrestaShopTableRows(\Db::getInstance());
    }

    // ---- end of rows ----

    // ---- Carriers ----

    /**
     * CarrierEditor is about to change a carrier: the settings of its version in use are read once,
     * at the first call for that id_reference, and compared with those of the version in use at
     * the end of the call (it may be a new version).
     */
    public function carrierWillChange(int $idReference): void
    {
        if ($idReference <= 0 || isset($this->carriers[$idReference]) || !$this->hasRoom()) {
            return;
        }
        $before = $this->shop->carrierState($idReference, $this->idShop);
        if (null !== $before) {
            $this->carriers[$idReference] = ['reference' => $idReference, 'before' => $before];
        }
    }

    /**
     * @param list<string> $classes short class names
     */
    public function reportsItself(array $classes): void
    {
        $this->selfReported = array_values(array_unique(array_merge($this->selfReported, $classes)));
    }

    public function ignoresConfiguration(string $key): void
    {
        $this->ignoredKeys = array_values(array_unique(array_merge($this->ignoredKeys, [strtoupper($key)])));
    }

    // ---- end of carriers ----

    // Stock (phase 2) ---------------------------------------------------------------------------

    /**
     * StockGateway is about to move this line on purpose (stock_set_quantity, or the undo of a
     * stock change). Called before the core writes the lines.
     */
    public function stockWillMove(int $idProduct, int $idProductAttribute, int $idShop): void
    {
        $this->stockMoves[$idProduct . ':' . $idProductAttribute] ??= $idShop;
    }

    // Modules (phase 2) -------------------------------------------------------------------------

    /**
     * ModuleSwitcher is about to enable or disable the module.
     *
     * @param list<int> $enabledShops shops where the module runs before the switch
     */
    public function moduleWillSwitch(string $name, int $idModule, array $enabledShops): void
    {
        if (isset($this->modules[$name]) || !$this->hasRoom()) {
            // Switched twice by the same call: the state before its first switch is kept.
            return;
        }
        $this->modules[$name] = ['name' => $name, 'id' => $idModule, 'before' => self::shopIds($enabledShops), 'after' => null];
    }

    /**
     * The switch is over (or stopped half way: what it did is recorded all the same).
     *
     * @param list<int> $enabledShops shops where the module runs now
     */
    public function moduleSwitched(string $name, array $enabledShops): void
    {
        if (isset($this->modules[$name])) {
            $this->modules[$name]['after'] = self::shopIds($enabledShops);
        }
    }

    /**
     * A customer was deleted during the call: what the call recorded of them (the customer, their
     * addresses, cart rules...) is kept without a name or a value.
     */
    public function personalDataErased(int $idCustomer): void
    {
        $ref = 'Customer:' . $idCustomer;
        if (!in_array($ref, $this->erased, true)) {
            $this->erased[] = $ref;
        }
    }

    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    /**
     * A write could not be recorded (error in a history hook, logged by the caller): the set stays
     * listed but must not be undone, it would be partial.
     */
    public function markIncomplete(): void
    {
        $this->note = ChangeSet::NOTE_INCOMPLETE;
    }

    /**
     * Why the set cannot be undone as a whole, or null.
     */
    public function note(): ?string
    {
        return $this->truncated ? ChangeSet::NOTE_TRUNCATED : $this->note;
    }

    /**
     * Reads the state after the call and keeps what actually changed, in the order of the writes.
     *
     * @return list<ChangeRecord>
     */
    public function records(): array
    {
        $records = $this->collectRecords();
        if ([] === $this->erased) {
            return $records;
        }

        // Listed for traceability, without a name or a value: the person was erased.
        return array_map(
            fn (ChangeRecord $record): ChangeRecord => in_array($record->objectRef(), $this->erased, true)
                || in_array($record->ownerRef, $this->erased, true) || in_array($record->formerOwnerRef, $this->erased, true)
                ? new ChangeRecord(ChangeOperation::DELETE, $record->objectType, $record->objectId, '', ['reason' => DeletionPolicy::REASON_ERASED])
                : $record,
            $records
        );
    }

    /**
     * @return list<ChangeRecord>
     */
    private function collectRecords(): array
    {
        if ($this->truncated) {
            // Listed for traceability only: no state is read back, the set cannot be undone anyway.
            return $this->lightRecords();
        }
        $records = [];
        // Objects and rows of module tables, in the order of their first write.
        foreach (array_keys($this->order) as $entry) {
            $ref = substr($entry, 2);
            $record = match (true) {
                str_starts_with($entry, 'o:') && isset($this->objects[$ref]) => $this->objectRecord($this->objects[$ref]),
                str_starts_with($entry, 'r:') && isset($this->rows[$ref]) => $this->rowRecord($this->rows[$ref]),
                default => null,
            };
            if (null !== $record) {
                $records[] = $record;
            }
        }
        $records = self::withoutEmptiedContainers($records);
        foreach ($this->configuration as $entry) {
            $after = $this->shop->configurationValue($entry['key'], $entry['multilingual'], $entry['group'], $entry['shop']);
            if ($after->equals($entry['before'])) {
                continue;
            }
            $records[] = new ChangeRecord(
                ChangeOperation::CONFIGURATION,
                'Configuration',
                0,
                $entry['key'],
                [
                    'id_shop_group' => $entry['group'],
                    'id_shop' => $entry['shop'],
                    'multilingual' => $entry['multilingual'],
                    'before' => $entry['before']->toArray(),
                    'after' => $after->toArray(),
                ],
                $entry['key']
            );
        }
        $stockRecords = [];
        foreach ($this->stock as $line) {
            $record = $this->stockRecord($line);
            if (null !== $record) {
                $stockRecords[] = $record;
            }
        }
        foreach (self::withLoweredPacks($stockRecords, $this->loweredPacks()) as $record) {
            $records[] = $record;
        }
        foreach ($this->modules as $module) {
            $record = self::moduleRecord($module);
            if (null !== $record) {
                $records[] = $record;
            }
        }
        // ---- Carriers ----
        foreach ($this->carriers as $entry) {
            $record = $this->carrierRecord($entry);
            if (null !== $record) {
                $records[] = $record;
            }
        }

        // ---- Product links ----
        // After the objects: undone first, before the product or the feature values they point to.
        foreach ($this->links as $entry) {
            $record = $this->linksRecord($entry);
            if (null !== $record) {
                $records[] = $record;
            }
        }
        // ---- end of product links ----

        return $records;
    }

    // ---- Product links ----

    /**
     * @param array{id: int, kind: string, before: array<string, mixed>} $entry
     */
    private function linksRecord(array $entry): ?ChangeRecord
    {
        $product = $this->objects[ProductLinks::PRODUCT_CLASS . ':' . $entry['id']] ?? null;
        if (null !== $product && ChangeOperation::UPDATE !== $product['operation']) {
            // Created by the call (undone by deleting it, links included) or deleted by it (not undoable).
            return null;
        }
        $after = $this->shop->productLinks($entry['id'], $entry['kind'], $this->idShop);
        if (null === $after) {
            return null;
        }
        $after = ProductLinks::normalize($entry['kind'], $after);
        if (ProductLinks::equals($entry['kind'], $entry['before'], $after)) {
            return null;
        }
        $label = $this->shop->productName($entry['id'], $this->idShop, $this->idLang);

        return new ChangeRecord(
            ChangeOperation::PRODUCT_LINKS,
            ProductLinks::PRODUCT_CLASS,
            $entry['id'],
            '' !== $label ? $label : (string) ($product['label'] ?? ''),
            ['kind' => $entry['kind'], 'id_lang' => $this->idLang, 'before' => $entry['before'], 'after' => $after]
        );
    }

    // ---- end of product links ----

    // ---- Carriers ----

    /**
     * @param array{reference: int, before: array<string, mixed>} $entry
     */
    private function carrierRecord(array $entry): ?ChangeRecord
    {
        $after = $this->shop->carrierState($entry['reference'], $this->idShop);
        if (null === $after) {
            return null;
        }
        $changed = CarrierState::changedKeys($entry['before'], $after);
        if ([] === $changed) {
            return null;
        }

        return new ChangeRecord(ChangeOperation::CARRIER, 'Carrier', $entry['reference'], (string) ($after['name'] ?? ''), [
            'id_carrier_before' => (int) ($entry['before']['id_carrier'] ?? 0),
            'id_carrier_after' => (int) ($after['id_carrier'] ?? 0),
            'changed' => $changed,
            'before' => $entry['before'],
            'after' => $after,
        ]);
    }

    // ---- end of carriers ----

    /**
     * @param array{operation: ChangeOperation, class: string, id: int, before: array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>}|null, label: string, owner: string, snapshot?: array<string, mixed>, reason?: string|null} $object
     */
    private function objectRecord(array $object): ?ChangeRecord
    {
        if (ChangeOperation::DELETE === $object['operation']) {
            return new ChangeRecord(ChangeOperation::DELETE, $object['class'], $object['id'], $object['label'], ['reason' => $object['reason'] ?? DeletionPolicy::REASON_NOT_LIGHT], null, $object['owner']);
        }
        // --- Deletions that can be undone (phase 2) ---
        if (ChangeOperation::DELETE_UNDOABLE === $object['operation']) {
            return $this->deletionRecord($object);
        }
        $current = $this->shop->load($object['class'], $object['id'], $this->idShop);
        if (null === $current) {
            // Gone by the end of the call (a write that failed half way, a delete by SQL): nothing to compare.
            return null;
        }
        $after = ObjectDiff::read($current, (array) $this->shop->fields($object['class']));
        $label = $this->shop->label($current, $this->idLang) ?: $object['label'];

        if (ChangeOperation::CREATE === $object['operation']) {
            $payload = ['fingerprint' => ObjectDiff::fingerprint($after)];
            // Its shops, so that undoing the creation removes it from all of them (phase 2).
            $shops = $this->shop->shopsOf($object['class'], $object['id']);
            if ([] !== $shops) {
                $payload['shops'] = $shops;
            }

            return new ChangeRecord(ChangeOperation::CREATE, $object['class'], $object['id'], $label, $payload, null, self::ownerOf($current));
        }

        $diff = ObjectDiff::diff($object['before'] ?? ['fields' => [], 'lang' => []], $after);
        if (ObjectDiff::isEmpty($diff)) {
            return null;
        }

        // Given to another customer by the call (cart_rule_update with id_customer): both own a side.
        $owner = self::ownerOf($current);

        return new ChangeRecord(ChangeOperation::UPDATE, $object['class'], $object['id'], $label, $diff, null, $owner, $owner === $object['owner'] ? '' : $object['owner']);
    }

    // ---- Rows of module tables (SqlWrites) ----

    /**
     * @param array{table: string, key: array<string, string>, before: array<string, string|null>|null} $entry
     */
    private function rowRecord(array $entry): ?ChangeRecord
    {
        $table = $entry['table'];
        $key = $entry['key'];
        $before = $entry['before'];
        $after = $this->tableRows()->read($table, $key);
        $type = TableRow::type($table);
        $id = TableRow::objectId($key);
        $label = TableRow::label($key);
        $payload = ['table' => $table, 'key' => $key];
        if (!TableRow::isText($before ?? []) || !TableRow::isText($after ?? [])) {
            // A binary value would come back corrupted from the stored JSON: the call is listed, never undone.
            $this->markIncomplete();
        }

        if (null === $before) {
            // Inserted by the call, or inserted and deleted again: nothing left to undo then.
            return null === $after ? null : new ChangeRecord(ChangeOperation::ROW_INSERT, $type, $id, $label, $payload + ['fingerprint' => TableRow::fingerprint($after)], null, TableRow::owner($after));
        }
        if (null === $after) {
            if ([] !== TableRow::secrets($before)) {
                // Inserting it again would need its credentials, which the history never keeps.
                return new ChangeRecord(ChangeOperation::DELETE, $type, $id, $label, $payload + ['reason' => DeletionPolicy::REASON_CREDENTIALS], null, TableRow::owner($before));
            }

            return new ChangeRecord(ChangeOperation::ROW_DELETE, $type, $id, $label, $payload + ['row' => $before], null, TableRow::owner($before));
        }
        $columns = TableRow::diff($before, $after);
        if ([] === $columns) {
            return null;
        }
        $owner = TableRow::owner($after);
        $formerOwner = TableRow::owner($before);

        return new ChangeRecord(ChangeOperation::ROW_UPDATE, $type, $id, $label, $payload + ['columns' => $columns], null, $owner, $owner === $formerOwner ? '' : $formerOwner);
    }

    // ---- end of rows ----

    // Stock (phase 2) ---------------------------------------------------------------------------

    private function isStockLine(string $class): bool
    {
        return self::STOCK_CLASS === $class || self::STOCK_CLASS . 'Core' === $class;
    }

    /**
     * @param int|null $before quantity before the call, null to read it from the database
     */
    private function stockLineWillChange(string $class, int $id, ?int $before): void
    {
        $ref = $class . ':' . $id;
        if (isset($this->stock[$ref])) {
            return;
        }
        $current = $this->shop->load($class, $id, $this->idShop);
        if (null === $current || !$this->hasRoom()) {
            return;
        }
        $state = ObjectDiff::read($current, (array) $this->shop->fields($class))['fields'];
        $idProduct = (int) ($state['id_product'] ?? 0);
        $product = $idProduct > 0 ? $this->shop->load('Product', $idProduct, $this->idShop) : null;
        $this->stock[$ref] = [
            'class' => $class,
            'id' => $id,
            'id_product' => $idProduct,
            'id_product_attribute' => (int) ($state['id_product_attribute'] ?? 0),
            'before' => $before ?? (int) ($state['quantity'] ?? 0),
            'label' => null === $product ? '' : $this->shop->label($product, $this->idLang),
        ];
    }

    /**
     * @param array{class: string, id: int, id_product: int, id_product_attribute: int, before: int, label: string} $line
     */
    private function stockRecord(array $line): ?ChangeRecord
    {
        $current = $this->shop->load($line['class'], $line['id'], $this->idShop);
        if (null === $current) {
            return null;
        }
        $after = (int) (ObjectDiff::read($current, (array) $this->shop->fields($line['class']))['fields']['quantity'] ?? 0);
        $delta = $after - $line['before'];
        if (0 === $delta) {
            // Saved for its location, its out-of-stock behaviour, its physical quantity: no movement.
            return null;
        }
        $key = $line['id_product'] . ':' . $line['id_product_attribute'];
        if ([] !== $this->stockMoves && !isset($this->stockMoves[$key])) {
            // Moved by PrestaShop because of the line moved on purpose (total of the combinations,
            // pack items): undoing that one moves it back. Not kept, so that it does not take the
            // place of real versions of that line in the history (ChangeStore::KEEP_PER_OBJECT).
            return null;
        }
        $payload = [
            'id_product' => $line['id_product'],
            'id_product_attribute' => $line['id_product_attribute'],
            // The shop the movement is made from: StockAvailable::updateQuantity() finds the line of
            // its group itself when the group shares its stock.
            'id_shop' => $this->stockMoves[$key] ?? $this->idShop,
            'delta' => $delta,
            'quantity_before' => $line['before'],
            'quantity_after' => $after,
        ];

        return new ChangeRecord(ChangeOperation::STOCK, $line['class'], $line['id'], $line['label'], $payload);
    }

    /**
     * Products moved down by PrestaShop because a product they contain moved down (packs of
     * type "both"): an undo of that move raises the product, never the packs (the core only lowers
     * packs). Named on the stock records, so the preview says what does not come back.
     *
     * @return list<int>
     */
    private function loweredPacks(): array
    {
        if ([] === $this->stockMoves) {
            return [];
        }
        $moved = array_map(static fn (string $key): int => (int) strstr($key, ':', true), array_keys($this->stockMoves));
        $packs = [];
        foreach ($this->stock as $line) {
            if (in_array($line['id_product'], $moved, true)) {
                continue;
            }
            $current = $this->shop->load($line['class'], $line['id'], $this->idShop);
            $after = null === $current ? $line['before'] : (int) (ObjectDiff::read($current, (array) $this->shop->fields($line['class']))['fields']['quantity'] ?? 0);
            if ($after < $line['before']) {
                $packs[] = $line['id_product'];
            }
        }

        return array_values(array_unique($packs));
    }

    /**
     * @param list<ChangeRecord> $records
     * @param list<int> $packs
     *
     * @return list<ChangeRecord>
     */
    private static function withLoweredPacks(array $records, array $packs): array
    {
        if ([] === $packs) {
            return $records;
        }

        return array_map(
            static fn (ChangeRecord $record): ChangeRecord => new ChangeRecord($record->operation, $record->objectType, $record->objectId, $record->label, $record->payload + ['packs_lowered' => $packs]),
            $records
        );
    }

    // Modules (phase 2) -------------------------------------------------------------------------

    /**
     * @param array{name: string, id: int, before: list<int>, after: list<int>|null} $module
     */
    private static function moduleRecord(array $module): ?ChangeRecord
    {
        $after = $module['after'] ?? $module['before'];
        $before = [];
        $now = [];
        foreach (self::shopIds(array_merge($module['before'], $after)) as $idShop) {
            $wasActive = in_array($idShop, $module['before'], true);
            $isActive = in_array($idShop, $after, true);
            if ($wasActive !== $isActive) {
                $before[$idShop] = $wasActive;
                $now[$idShop] = $isActive;
            }
        }
        if ([] === $before) {
            return null;
        }

        return new ChangeRecord(ChangeOperation::MODULE, 'Module', $module['id'], $module['name'], [
            'name' => $module['name'],
            'active_before' => $before,
            'active_after' => $now,
        ]);
    }

    /**
     * @param array<int|string, mixed> $ids
     *
     * @return list<int>
     */
    private static function shopIds(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    /**
     * @return list<ChangeRecord>
     */
    private function lightRecords(): array
    {
        $records = [];
        foreach ($this->objects as $object) {
            $records[] = new ChangeRecord($object['operation'], $object['class'], $object['id'], $object['label'], [], null, $object['owner']);
        }
        foreach ($this->configuration as $entry) {
            $records[] = new ChangeRecord(ChangeOperation::CONFIGURATION, 'Configuration', 0, $entry['key'], [
                'id_shop_group' => $entry['group'],
                'id_shop' => $entry['shop'],
            ], $entry['key']);
        }
        foreach ($this->links as $entry) {
            $records[] = new ChangeRecord(ChangeOperation::PRODUCT_LINKS, ProductLinks::PRODUCT_CLASS, $entry['id'], '', ['kind' => $entry['kind']]);
        }
        foreach ($this->stock as $line) {
            $records[] = new ChangeRecord(ChangeOperation::STOCK, $line['class'], $line['id'], $line['label'], [
                'id_product' => $line['id_product'],
                'id_product_attribute' => $line['id_product_attribute'],
            ]);
        }
        foreach ($this->modules as $module) {
            $records[] = new ChangeRecord(ChangeOperation::MODULE, 'Module', $module['id'], $module['name'], ['name' => $module['name']]);
        }
        foreach ($this->carriers as $entry) {
            $records[] = new ChangeRecord(ChangeOperation::CARRIER, 'Carrier', $entry['reference'], (string) ($entry['before']['name'] ?? ''), []);
        }
        foreach ($this->rows as $entry) {
            $operation = null === $entry['before'] ? ChangeOperation::ROW_INSERT : ChangeOperation::ROW_UPDATE;
            $records[] = new ChangeRecord($operation, TableRow::type($entry['table']), TableRow::objectId($entry['key']), TableRow::label($entry['key']), []);
        }

        return $records;
    }

    // --- Deletions that can be undone (phase 2) ---

    /**
     * A light object deleted by the call, checked once the call is over: still there on some shop
     * means it was only taken off some shops (CMS page shared between shops), which a recreation
     * would not undo.
     *
     * @param array{operation: ChangeOperation, class: string, id: int, before: array{fields: array<string, string|null>, lang: array<string, array<int, string|null>>}|null, label: string, owner: string, snapshot?: array<string, mixed>, reason?: string|null} $object
     */
    private function deletionRecord(array $object): ?ChangeRecord
    {
        $snapshot = $object['snapshot'] ?? [];
        if ($this->shop->exists($object['class'], $object['id'])) {
            if ($this->shop->shopsOf($object['class'], $object['id']) === DeletionSnapshot::shops($snapshot)) {
                // The delete did not happen (refused by the core or a module): nothing changed.
                return null;
            }

            return new ChangeRecord(ChangeOperation::DELETE, $object['class'], $object['id'], $object['label'], ['reason' => DeletionPolicy::REASON_PARTIAL], null, $object['owner']);
        }

        return new ChangeRecord(ChangeOperation::DELETE_UNDOABLE, $object['class'], $object['id'], $object['label'], $snapshot, null, $object['owner']);
    }

    /**
     * A container deleted with what it held (CMSCategory::delete() deletes its pages and
     * sub-categories first) is not light: kept as a deletion that cannot be undone.
     *
     * @param list<ChangeRecord> $records
     *
     * @return list<ChangeRecord>
     */
    private static function withoutEmptiedContainers(array $records): array
    {
        $deleted = [];
        foreach ($records as $record) {
            if (ChangeOperation::DELETE_UNDOABLE === $record->operation) {
                $deleted[] = ['class' => $record->objectType, 'id' => $record->objectId, 'state' => DeletionSnapshot::stateFor($record->payload, 0)];
            }
        }
        $parents = DeletionPolicy::parentsLosingChildren($deleted);
        if ([] === $parents) {
            return $records;
        }
        foreach ($records as $index => $record) {
            if (ChangeOperation::DELETE_UNDOABLE === $record->operation && in_array($record->objectRef(), $parents, true)) {
                $records[$index] = new ChangeRecord(ChangeOperation::DELETE, $record->objectType, $record->objectId, $record->label, ['reason' => DeletionPolicy::REASON_NOT_EMPTY], null, $record->ownerRef);
            }
        }

        return $records;
    }

    /**
     * The customer whose data the object holds: the customer itself, or the one its id_customer
     * names (address, cart rule, cart, order...). Read before the call for an update or a deletion.
     */
    private static function ownerOf(object $object): string
    {
        if ($object instanceof \Customer) {
            return (int) $object->id > 0 ? 'Customer:' . (int) $object->id : '';
        }
        $idCustomer = property_exists($object, 'id_customer') ? (int) $object->id_customer : 0;

        return $idCustomer > 0 ? 'Customer:' . $idCustomer : '';
    }

    /**
     * @return array{ref: string, class: string, id: int}|null
     */
    private function track(object $object): ?array
    {
        $class = get_class($object);
        $short = substr((string) strrchr('\\' . $class, '\\'), 1);
        if (in_array($short, self::IGNORED_CLASSES, true) || in_array($short, $this->selfReported, true)
            || str_starts_with($short, 'MintyMcpServer') || str_starts_with($class, 'Mintfull\\')
        ) {
            return null;
        }
        $id = property_exists($object, 'id') ? (int) $object->id : 0;
        if ($id <= 0 || null === $this->shop->fields($class)) {
            return null;
        }

        return ['ref' => $class . ':' . $id, 'class' => $class, 'id' => $id];
    }

    private function hasRoom(): bool
    {
        // Product links, stock lines and modules count too: a bulk change of 1000 products stays bounded.
        if (count($this->objects) + count($this->configuration) + count($this->links) + count($this->stock) + count($this->modules) + count($this->carriers) + count($this->rows) < self::MAX_OBJECTS) {
            return true;
        }
        $this->truncated = true;

        return false;
    }
}
