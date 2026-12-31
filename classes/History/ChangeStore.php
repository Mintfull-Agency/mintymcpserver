<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Repository\TokenRepository;

/**
 * Storage of the history: one row per change set, one row per changed object.
 *
 * Kept small on purpose: only the fields that changed are stored (compressed), the last
 * KEEP_PER_OBJECT versions of each object, and nothing older than KEEP_DAYS days. The clean-up
 * runs on the indexes after each save, so there is no cron job to set up.
 */
class ChangeStore
{
    public const TABLE_SET = 'mintymcpserver_change_set';
    public const TABLE_CHANGE = 'mintymcpserver_change';

    public const KEEP_PER_OBJECT = 3;
    public const KEEP_DAYS = 30;

    /**
     * Above this (JSON, before compression), the object is listed but the set cannot be undone.
     * Also the most one stored payload may expand to when read. A listing reads 30 sets at most,
     * each of up to ChangeRecording::MAX_OBJECTS payloads: listings stay bounded, not small.
     * Rows written before this limit with a larger JSON read as not kept (too large).
     */
    private const MAX_PAYLOAD_BYTES = 1_000_000;
    /**
     * JSON kept for a whole set: loading one set in full (preview, undo) stays far below a 512 MB
     * PHP limit. A call over it (500 objects of long texts) is listed, not undoable. 50 products of
     * descriptions near MAX_PAYLOAD_BYTES (catalog_update_product_texts at most) fit: 76 MB loaded.
     */
    private const MAX_SET_PAYLOAD_BYTES = 64_000_000;
    /** Rows removed per clean-up of old entries: bounded so a save never waits on a big purge. */
    private const PURGE_BATCH = 1000;
    private const INSERT_BATCH = 5;
    private const MAX_LATER_CHANGES = 200;
    /** Longest text kept in an outline: listings show field names, not values. */
    private const OUTLINE_LENGTH = 120;
    /**
     * Entries kept per list below the first two levels of an outline: a links record can hold
     * thousands of short values (custom features). The first two levels (field names, link kind,
     * stock and module data) are kept whole: that is what an outline is read for.
     */
    private const OUTLINE_ENTRIES = 20;
    /** Deepest page a listing serves: further, the offset would overflow. */
    private const MAX_PAGE = 10000;

    /** True while a write batch runs (keepAllVersions()). */
    private bool $keepAllVersions = false;

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * While on, a save drops no version of the objects it changed: a write batch may change one
     * object more than KEEP_PER_OBJECT times, and each of its items must stay undoable. The next
     * change of the object made outside a batch brings it back to KEEP_PER_OBJECT versions.
     */
    public function keepAllVersions(bool $keep): void
    {
        $this->keepAllVersions = $keep;
    }

    /**
     * @param list<ChangeRecord> $records
     * @param string|null $note why the set cannot be undone as a whole (ChangeSet::NOTE_*), from the recording
     * @param bool $keepEmpty true for a revert: it is stored even when it had nothing left to write, so the
     *                        reverted set is marked as such; and for an incomplete call, listed even
     *                        when none of its writes could be recorded
     *
     * @return int|null id of the change set, null when nothing changed or the save failed
     */
    public function save(
        int $idShop,
        int $idEmployee,
        ?int $idToken,
        string $tool,
        string $status,
        array $records,
        ?string $note,
        ?int $revertsId = null,
        bool $keepEmpty = false,
    ): ?int {
        if ([] === $records && !$keepEmpty) {
            return null;
        }

        $encoded = [];
        $total = 0;
        foreach ($records as $record) {
            $json = self::json($record->payload);
            $total += strlen($json);
            if ($total > self::MAX_SET_PAYLOAD_BYTES) {
                // Kept for traceability only: nothing of it could be undone in one request.
                $encoded = array_fill(0, count($records), '');
                $note = ChangeSet::NOTE_TOO_LARGE;
                break;
            }
            $payload = strlen($json) > self::MAX_PAYLOAD_BYTES ? '' : base64_encode((string) gzcompress($json, 6));
            if ('' === $payload) {
                $note = ChangeSet::NOTE_TOO_LARGE;
            }
            $encoded[] = $payload;
        }
        if (null === $note) {
            foreach ($records as $record) {
                if (!$record->operation->isUndoable()) {
                    $note = ChangeSet::NOTE_DELETION;
                    break;
                }
            }
        }

        $now = date('Y-m-d H:i:s');
        $saved = $this->db->insert(self::TABLE_SET, [
            'id_shop' => $idShop,
            'id_employee' => $idEmployee,
            'id_mintymcpserver_token' => $idToken,
            'tool' => pSQL(mb_substr($tool, 0, 64)),
            'status' => pSQL($status),
            'note' => null === $note ? null : pSQL($note),
            'object_count' => count($records),
            'reverts_change_set' => $revertsId,
            'date_add' => $now,
        ], true);
        $idSet = $saved ? (int) $this->db->Insert_ID() : 0;
        if ($idSet <= 0) {
            return null;
        }

        $rows = [];
        foreach ($records as $index => $record) {
            $rows[] = [
                'id_change_set' => $idSet,
                'id_shop' => $idShop,
                'operation' => pSQL($record->operation->value),
                'object_type' => pSQL(mb_substr($record->objectType, 0, 128)),
                'object_id' => $record->objectId,
                'object_ref' => pSQL($record->objectRef()),
                'owner_ref' => pSQL(mb_substr($record->ownerRef, 0, 64)),
                'former_owner_ref' => pSQL(mb_substr($record->formerOwnerRef, 0, 64)),
                'label' => pSQL(mb_substr($record->label, 0, 255)),
                // base64 of compressed JSON: plain ASCII, safe through pSQL.
                'payload' => $encoded[$index],
                'date_add' => $now,
            ];
        }
        // A few rows per query: payloads can be large, and max_allowed_packet is often 16 MB.
        foreach (array_chunk($rows, self::INSERT_BATCH) as $batch) {
            if (!$this->db->insert(self::TABLE_CHANGE, $batch)) {
                $this->db->delete(self::TABLE_CHANGE, '`id_change_set` = ' . $idSet);
                $this->db->delete(self::TABLE_SET, '`id_change_set` = ' . $idSet);

                return null;
            }
        }

        // A set that cannot be undone (bulk over the limit, incomplete) must not push the older
        // undoable versions of its objects out of the history. Nor must an undo: undoing the last
        // change of a batch would drop the first ones, still to be undone.
        if (null === $note && null === $revertsId && !$this->keepAllVersions) {
            $this->keepLatestVersions($idShop, array_map(static fn (ChangeRecord $record): string => $record->objectRef(), $records));
        }
        $this->purgeOld();

        return $idSet;
    }

    public function linkLog(int $idSet, int $idLog): void
    {
        $this->db->update(self::TABLE_SET, ['id_mintymcpserver_log' => $idLog], '`id_change_set` = ' . $idSet);
    }

    public function markReverted(int $idSet, int $byIdSet): void
    {
        $this->db->update(self::TABLE_SET, ['reverted_by_change_set' => $byIdSet], '`id_change_set` = ' . $idSet);
    }

    /**
     * Takes the change set for an undo, atomically: two undos at once (double click, retry) must
     * not both write. The marker 0 means "being undone" (ChangeSet::NOTE_IN_PROGRESS).
     *
     * @return bool false when it is already undone or being undone
     */
    public function claim(int $idSet): bool
    {
        return $this->db->execute(
            'UPDATE `' . _DB_PREFIX_ . self::TABLE_SET . '` SET `reverted_by_change_set` = 0'
            . ' WHERE `id_change_set` = ' . $idSet . ' AND `reverted_by_change_set` IS NULL'
        ) && 1 === (int) $this->db->Affected_Rows();
    }

    /**
     * Gives the change set back after an undo that wrote nothing.
     */
    public function release(int $idSet): void
    {
        $this->db->update(self::TABLE_SET, ['reverted_by_change_set' => null], '`id_change_set` = ' . $idSet . ' AND `reverted_by_change_set` = 0', 0, true);
    }

    /**
     * Removes every version kept of a deleted customer and of what holds their data (addresses,
     * cart rules...), all shops: a customer erased from the shop must not live on in the history
     * (GDPR), whatever change recorded them. The sets that lose versions are marked, so they are
     * not taken for expired ones nor undone partially.
     */
    public function forgetCustomer(int $idCustomer): void
    {
        if ($idCustomer <= 0) {
            return;
        }
        // The customer's own versions carry their ref as owner too (upgrade 1.2.1 for the older ones).
        $ref = '\'Customer:' . $idCustomer . '\'';
        $where = '`owner_ref` = ' . $ref . ' OR `former_owner_ref` = ' . $ref;
        $rows = $this->db->executeS('SELECT DISTINCT `id_change_set` FROM `' . _DB_PREFIX_ . self::TABLE_CHANGE . '` WHERE ' . $where);
        $sets = array_map(static fn (array $row): int => (int) $row['id_change_set'], is_array($rows) ? $rows : []);
        if ([] === $sets) {
            return;
        }
        if (!$this->db->delete(self::TABLE_CHANGE, $where)) {
            throw new \RuntimeException($this->db->getMsgError());
        }
        foreach (array_chunk($sets, 500) as $chunk) {
            $this->db->update(self::TABLE_SET, ['note' => ChangeSet::NOTE_ERASED], '`note` IS NULL AND `id_change_set` IN (' . implode(', ', $chunk) . ')');
        }
    }

    /**
     * A deleted employee's changes are kept for the super administrators, detached from the id
     * (a new employee could get it back on some MySQL versions).
     */
    public function forgetEmployee(int $idEmployee): void
    {
        $this->db->update(self::TABLE_SET, ['id_employee' => 0], '`id_employee` = ' . $idEmployee);
    }

    /**
     * Tool and parent of a change set, without its payloads: enough to follow a chain of undos.
     *
     * @return array{tool: string, reverts: int|null}|null
     */
    public function parentOf(int $idShop, int $idSet): ?array
    {
        $row = $this->db->getRow(
            'SELECT `tool`, `reverts_change_set` FROM `' . _DB_PREFIX_ . self::TABLE_SET . '`'
            . ' WHERE `id_shop` = ' . $idShop . ' AND `id_change_set` = ' . $idSet,
            false
        );

        return is_array($row) ? ['tool' => (string) $row['tool'], 'reverts' => null === $row['reverts_change_set'] ? null : (int) $row['reverts_change_set']] : null;
    }

    public function find(int $idShop, int $idSet): ?ChangeSet
    {
        $sets = $this->load(' WHERE s.`id_shop` = ' . $idShop . ' AND s.`id_change_set` = ' . $idSet . self::fresh(), 1, 0);

        return $sets[0] ?? null;
    }

    /**
     * The set with its long values cut (outline()): what a listing or an access check reads, at
     * a small cost whatever the size of the texts it changed. Never undone as such.
     */
    public function findOutline(int $idShop, int $idSet): ?ChangeSet
    {
        $sets = $this->load(' WHERE s.`id_shop` = ' . $idShop . ' AND s.`id_change_set` = ' . $idSet . self::fresh(), 1, 0, true);

        return $sets[0] ?? null;
    }

    /**
     * Newest first. $idEmployee limits to the changes of one employee; $objectRef to one object.
     *
     * @return array{total: int, sets: list<ChangeSet>}
     */
    public function page(int $idShop, ?int $idEmployee, ?string $objectRef, int $page, int $perPage, ?int $idToken = null, ?int $lastMinutes = null): array
    {
        $page = max(1, min($page, self::MAX_PAGE));
        $where = ' WHERE s.`id_shop` = ' . $idShop . self::fresh();
        if (null !== $idEmployee) {
            $where .= ' AND s.`id_employee` = ' . $idEmployee;
        }
        // One conversation with the MCP client: the changes of one connection over the last minutes.
        if (null !== $idToken) {
            $where .= ' AND s.`id_mintymcpserver_token` = ' . $idToken;
        }
        if (null !== $lastMinutes && $lastMinutes > 0) {
            // Same clock as date_add (PHP), whatever the time zone of MySQL.
            $where .= ' AND s.`date_add` >= \'' . date('Y-m-d H:i:s', time() - min($lastMinutes, self::KEEP_DAYS * 1440) * 60) . '\'';
        }
        if (null !== $objectRef && '' !== $objectRef) {
            // ---- Product links ----
            // The links of a product have their own refs ("Product:7:categories"): part of its history too.
            $linksRef = addcslashes(pSQL($objectRef), '%_') . ':%';
            // ---- end of product links ----
            $where .= ' AND s.`id_change_set` IN (SELECT c.`id_change_set` FROM `' . _DB_PREFIX_ . self::TABLE_CHANGE . '` c'
                . ' WHERE c.`id_shop` = ' . $idShop . ' AND (c.`object_ref` = \'' . pSQL($objectRef) . '\''
                . ' OR c.`object_ref` LIKE \'' . $linksRef . '\'))';
        }
        $total = (int) $this->db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE_SET . '` s' . $where);

        // Outlines: a page of 10 sets of 50 long descriptions decoded in full needs more than 700 MB.
        return ['total' => $total, 'sets' => $this->load($where, $perPage, max(0, ($page - 1) * $perPage), true)];
    }

    /**
     * Change sets that touched one of these objects after $afterIdSet and are still in place:
     * they must be undone first.
     *
     * @param list<string> $objectRefs
     *
     * @return list<int>
     */
    public function laterChangesOf(int $idShop, array $objectRefs, int $afterIdSet, ?int $idEmployee = null): array
    {
        if ([] === $objectRefs) {
            return [];
        }
        $refs = implode(', ', array_map(static fn (string $ref): string => '\'' . pSQL($ref) . '\'', $objectRefs));
        // The links of a product have refs of their own ("Product:7:categories"): part of the object too.
        $linked = implode(' OR ', array_map(static fn (string $ref): string => 'c.`object_ref` LIKE \'' . addcslashes(pSQL($ref), '%_') . ':%\'', $objectRefs));
        $rows = $this->db->executeS(
            'SELECT DISTINCT c.`id_change_set` FROM `' . _DB_PREFIX_ . self::TABLE_CHANGE . '` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . self::TABLE_SET . '` s ON (s.`id_change_set` = c.`id_change_set`)'
            . ' WHERE c.`id_shop` = ' . $idShop . ' AND (c.`object_ref` IN (' . $refs . ') OR ' . $linked . ')'
            . ' AND c.`id_change_set` > ' . $afterIdSet
            . ' AND s.`reverted_by_change_set` IS NULL'
            . (null === $idEmployee ? '' : ' AND s.`id_employee` = ' . $idEmployee)
            // Past a batch undo (BatchRevert::MAX_CHANGES sets and as many undos), still enough to see the others.
            . ' ORDER BY c.`id_change_set` DESC LIMIT ' . self::MAX_LATER_CHANGES
        );

        return array_map(static fn (array $row): int => (int) $row['id_change_set'], is_array($rows) ? $rows : []);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return string '' when the payload is over MAX_PAYLOAD_BYTES once encoded as JSON
     */
    public static function encode(array $payload): string
    {
        $json = self::json($payload);
        if (strlen($json) > self::MAX_PAYLOAD_BYTES) {
            return '';
        }

        return base64_encode((string) gzcompress($json, 6));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @return array<string, mixed>|null null when the payload is missing or damaged
     */
    public static function decode(string $stored): ?array
    {
        if ('' === $stored) {
            return null;
        }
        $binary = base64_decode($stored, true);
        if (false === $binary) {
            return null;
        }
        // A damaged row must not print a PHP warning in the middle of a page: the caller treats
        // null as "cannot be undone" (ChangeSet::blocker()).
        set_error_handler(static fn (): bool => true);
        try {
            // Bounded: a row is never expanded beyond what encode() accepts.
            $json = gzuncompress($binary, self::MAX_PAYLOAD_BYTES);
        } finally {
            restore_error_handler();
        }
        $payload = false === $json ? null : json_decode($json, true);

        return is_array($payload) ? $payload : null;
    }

    /**
     * @return list<ChangeSet>
     */
    /**
     * The retention also applies when reading: a set past it is gone, purged or not yet.
     */
    private static function fresh(): string
    {
        return ' AND s.`date_add` >= DATE_SUB(NOW(), INTERVAL ' . self::KEEP_DAYS . ' DAY)';
    }

    private function load(string $where, int $limit, int $offset, bool $outline = false): array
    {
        $rows = $this->db->executeS(
            'SELECT s.*, CONCAT(e.`firstname`, \' \', e.`lastname`) AS employee_name, t.`name` AS token_name'
            . ' FROM `' . _DB_PREFIX_ . self::TABLE_SET . '` s'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON (e.`id_employee` = s.`id_employee`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . TokenRepository::TABLE . '` t ON (t.`id_mintymcpserver_token` = s.`id_mintymcpserver_token`)'
            . $where
            . ' ORDER BY s.`id_change_set` DESC'
            . ' LIMIT ' . max(0, $offset) . ', ' . max(1, $limit)
        );
        $rows = is_array($rows) ? $rows : [];
        if ([] === $rows) {
            return [];
        }

        $recordsBySet = [];
        // Set by set: the stored payloads of one set only are in memory at a time.
        foreach ($rows as $row) {
            $idSet = (int) $row['id_change_set'];
            $changes = $this->db->executeS(
                'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE_CHANGE . '`'
                . ' WHERE `id_change_set` = ' . $idSet
                . ' ORDER BY `id_change` ASC'
            );
            foreach (is_array($changes) ? $changes : [] as $change) {
                $record = self::record($change, $outline);
                if (null !== $record) {
                    $recordsBySet[$idSet][] = $record;
                }
            }
            unset($changes);
        }

        $sets = [];
        foreach ($rows as $row) {
            $id = (int) $row['id_change_set'];
            $sets[] = new ChangeSet(
                $id,
                (int) $row['id_shop'],
                (int) $row['id_employee'],
                trim((string) ($row['employee_name'] ?? '')),
                null === $row['id_mintymcpserver_token'] ? null : (int) $row['id_mintymcpserver_token'],
                (string) ($row['token_name'] ?? ''),
                (string) $row['tool'],
                (string) $row['status'],
                null === $row['note'] || '' === $row['note'] ? null : (string) $row['note'],
                (int) $row['object_count'],
                null === $row['reverts_change_set'] ? null : (int) $row['reverts_change_set'],
                null === $row['reverted_by_change_set'] ? null : (int) $row['reverted_by_change_set'],
                (string) $row['date_add'],
                $recordsBySet[$id] ?? [],
                $outline
            );
        }

        return $sets;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function record(array $row, bool $outline = false): ?ChangeRecord
    {
        $operation = ChangeOperation::tryFrom((string) $row['operation']);
        if (null === $operation) {
            return null;
        }
        $payload = self::decode((string) $row['payload']) ?? [];
        if ($outline) {
            $payload = self::outline($payload);
        }
        $isConfiguration = ChangeOperation::CONFIGURATION === $operation;

        return new ChangeRecord(
            $operation,
            (string) $row['object_type'],
            (int) $row['object_id'],
            (string) $row['label'],
            $payload,
            $isConfiguration ? (string) $row['label'] : null,
            (string) ($row['owner_ref'] ?? ''),
            (string) ($row['former_owner_ref'] ?? '')
        );
    }

    /**
     * The payload with every long text cut and the deep lists shortened, the first two levels
     * whole: field names, operations, stock deltas, module names and deletion reasons read the
     * same, a non-empty payload stays so.
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    public static function outline(array $payload, int $depth = 0): array
    {
        if ($depth >= 2 && count($payload) > self::OUTLINE_ENTRIES) {
            $payload = array_slice($payload, 0, self::OUTLINE_ENTRIES, true);
        }
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = self::outline($value, $depth + 1);
            } elseif (is_string($value) && mb_strlen($value) > self::OUTLINE_LENGTH) {
                $payload[$key] = mb_substr($value, 0, self::OUTLINE_LENGTH) . '…';
            }
        }

        return $payload;
    }

    /**
     * Keeps the last KEEP_PER_OBJECT versions of each object just changed.
     *
     * A version is a change made by a tool that can be undone: undos, and sets that cannot be
     * undone, do not count. Otherwise following the advice "undo the later changes first" would
     * itself push the change to undo out of the history.
     *
     * @param list<string> $objectRefs
     */
    private function keepLatestVersions(int $idShop, array $objectRefs): void
    {
        if ([] === $objectRefs) {
            return;
        }
        $refs = implode(', ', array_map(static fn (string $ref): string => '\'' . pSQL($ref) . '\'', array_unique($objectRefs)));
        // Only the objects over the limit, usually none: one grouped query, then one delete per object.
        $versions = ' FROM `' . _DB_PREFIX_ . self::TABLE_CHANGE . '` c'
            . ' INNER JOIN `' . _DB_PREFIX_ . self::TABLE_SET . '` s ON (s.`id_change_set` = c.`id_change_set`'
            . ' AND s.`reverts_change_set` IS NULL AND s.`note` IS NULL)'
            . ' WHERE c.`id_shop` = ' . $idShop;
        $over = $this->db->executeS(
            'SELECT c.`object_ref`' . $versions . ' AND c.`object_ref` IN (' . $refs . ')'
            . ' GROUP BY c.`object_ref` HAVING COUNT(*) > ' . self::KEEP_PER_OBJECT
        );
        foreach (is_array($over) ? $over : [] as $row) {
            $ref = pSQL((string) $row['object_ref']);
            // executeS, not getValue: getValue appends its own LIMIT 1.
            $threshold = $this->db->executeS(
                'SELECT c.`id_change`' . $versions . ' AND c.`object_ref` = \'' . $ref . '\''
                . ' ORDER BY c.`id_change` DESC LIMIT ' . self::KEEP_PER_OBJECT . ', 1'
            );
            $idThreshold = is_array($threshold) && isset($threshold[0]) ? (int) $threshold[0]['id_change'] : 0;
            if ($idThreshold > 0) {
                $this->db->delete(
                    self::TABLE_CHANGE,
                    '`id_shop` = ' . $idShop . ' AND `object_ref` = \'' . $ref . '\' AND `id_change` <= ' . $idThreshold
                );
            }
        }
    }

    /**
     * Also run outside a save (1 MCP request in 200, History screen): without writes, rows past the
     * retention would stay stored, hidden by the reads only.
     */
    public function purgeOld(): void
    {
        $limit = 'DATE_SUB(NOW(), INTERVAL ' . self::KEEP_DAYS . ' DAY)';
        $this->db->delete(self::TABLE_CHANGE, '`date_add` < ' . $limit, self::PURGE_BATCH);
        $this->db->delete(self::TABLE_SET, '`date_add` < ' . $limit, self::PURGE_BATCH);
    }
}
