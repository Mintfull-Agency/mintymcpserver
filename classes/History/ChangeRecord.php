<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * One object changed by one tool call.
 *
 * - UPDATE: payload = ObjectDiff::diff() (old and new value of each changed field).
 * - CREATE: payload = ['fingerprint' => state of the object right after the call, 'shops' => its shops,
 *   when its class is per shop].
 * - DELETE: payload = ['reason' => DeletionPolicy::REASON_*] (traceability only; [] in older entries).
 * - DELETE_UNDOABLE: payload = the snapshot of PrestaShopObjects::snapshot() (DeletionSnapshot).
 * - CONFIGURATION: payload = ConfigurationValue::toArray() of before and after.
 * - PRODUCT_LINKS: payload = ['kind' => ProductLinks::KINDS, 'id_lang' => language of the call,
 *   'before' => link set, 'after' => link set] (ProductLinks::normalize() shapes).
 * - STOCK: payload = ['id_product', 'id_product_attribute', 'id_shop', 'delta', 'quantity_before',
 *   'quantity_after'] of the StockAvailable line moved on purpose (the lines PrestaShop moved
 *   along with it, total of the combinations or pack items, are not recorded: they follow it).
 * - MODULE: payload = ['name', 'active_before' => [id_shop => bool], 'active_after' => [id_shop => bool]],
 *   only the shops whose state changed.
 * - ROW_INSERT, ROW_UPDATE, ROW_DELETE (a row of a module table written by SQL, objectType
 *   "Table:<table>"): payload = ['table', 'key' => [column => value]] plus, for an insertion,
 *   'fingerprint' (TableRow::fingerprint() of the row after the call); for an update, 'columns'
 *   (TableRow::diff()); for a deletion, 'row' (every column before the call).
 */
final class ChangeRecord
{
    /**
     * @param string $objectType ObjectModel class name, or "Configuration"
     * @param int $objectId 0 for a configuration value
     * @param string $label what the history shows: product name, configuration key...
     * @param array<string, mixed> $payload
     * @param string $ownerRef "Customer:N" when the object holds data of that customer (the customer
     *                         itself, their addresses, cart rules...), for the GDPR purge; '' otherwise
     * @param string $formerOwnerRef the customer the object belonged to before the call, when the call
     *                               gave it to another one (its old values are theirs); '' otherwise
     */
    public function __construct(
        public readonly ChangeOperation $operation,
        public readonly string $objectType,
        public readonly int $objectId,
        public readonly string $label,
        public readonly array $payload,
        public readonly ?string $configurationKey = null,
        public readonly string $ownerRef = '',
        public readonly string $formerOwnerRef = '',
    ) {
    }

    /**
     * Identifies the object across change sets, for the retention per object.
     */
    public function objectRef(): string
    {
        if (null !== $this->configurationKey) {
            return mb_substr('Configuration:' . $this->configurationKey . ':' . ($this->payload['id_shop_group'] ?? 0) . ':' . ($this->payload['id_shop'] ?? 0), 0, 191);
        }
        // ---- Product links ----
        // One ref per kind: the links are kept and expire apart from the fields of the product.
        if (ChangeOperation::PRODUCT_LINKS === $this->operation) {
            return mb_substr($this->objectType . ':' . $this->objectId . ':' . $this->linkKind(), 0, 191);
        }
        // ---- end of product links ----
        // A row of a module table: its whole key, which may hold several columns or a string.
        if (TableRow::isRowType($this->objectType) && is_array($this->payload['key'] ?? null)) {
            return mb_substr($this->objectType . ':' . TableRow::keyText($this->payload['key']), 0, 191);
        }

        return mb_substr($this->objectType . ':' . $this->objectId, 0, 191);
    }

    /**
     * @return list<string>
     */
    public function changedFields(): array
    {
        // ---- Product links ----
        if (ChangeOperation::PRODUCT_LINKS === $this->operation) {
            return '' === $this->linkKind() ? [] : [$this->linkKind()];
        }
        // ---- end of product links ----
        // Stock and modules (phase 2): one field each.
        if (ChangeOperation::STOCK === $this->operation) {
            return ['quantity'];
        }
        if (ChangeOperation::MODULE === $this->operation) {
            return ['active'];
        }
        // ---- Carriers ----
        if (ChangeOperation::CARRIER === $this->operation) {
            return array_values(array_filter(
                is_array($this->payload['changed'] ?? null) ? $this->payload['changed'] : [],
                'is_string'
            ));
        }
        if (ChangeOperation::ROW_UPDATE === $this->operation) {
            return array_values(array_map('strval', array_keys(is_array($this->payload['columns'] ?? null) ? $this->payload['columns'] : [])));
        }
        if (ChangeOperation::UPDATE !== $this->operation) {
            return [];
        }
        /** @var array{fields: array<string, mixed>, lang: array<string, array<int, mixed>>} $diff */
        $diff = $this->payload + ['fields' => [], 'lang' => []];

        return ObjectDiff::fieldNames($diff);
    }

    // ---- Product links ----

    /**
     * The kind of links of a PRODUCT_LINKS record (ProductLinks::KINDS), '' when unknown or not kept.
     */
    public function linkKind(): string
    {
        $kind = $this->payload['kind'] ?? null;

        return is_string($kind) && ProductLinks::isKind($kind) ? $kind : '';
    }

    // ---- end of product links ----
}
