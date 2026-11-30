<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\ShopAdmin\MenuRepository;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;

/**
 * Change sets as the MCP tools and the back office show them.
 */
final class ChangeSetPresenter
{
    public const HIDDEN = '(hidden)';

    /** Objects that name a person: their label is shown only with personal_data.read. */
    private const PERSONAL_TYPES = ['Customer', 'Address', 'CustomerThread', 'CustomerMessage', 'Guest'];
    /**
     * Settings the module's own tools write (main menu, translation guidelines): their values are
     * shown. Any other configuration key was written during the call by PrestaShop or by another
     * module (from a hook of the tool's write), maybe a credential spelled outside the denylist of
     * ChangeRecording: its value is hidden, and still put back by an undo.
     */
    private const OWN_SETTINGS = [
        MenuRepository::ITEMS_KEY,
        TranslationGuidelines::STYLE,
        TranslationGuidelines::GLOSSARY,
        TranslationGuidelines::KEEP,
    ];
    /** Long texts (descriptions) are cut in listings: the full value stays in the history. */
    private const MAX_VALUE_LENGTH = 300;

    /**
     * @return array<string, mixed>
     */
    public static function summary(ChangeSet $set, bool $showPersonal = false): array
    {
        $objects = [];
        foreach ($set->records as $record) {
            $object = [
                'type' => $record->objectType,
                'id' => $record->objectId,
                'label' => self::label($record->objectType, $record->label, $showPersonal),
                'operation' => $record->operation->value,
                'fields' => ChangeOperation::CONFIGURATION === $record->operation ? [(string) $record->configurationKey] : $record->changedFields(),
            ] + self::details($record);
            // --- Deletions (phase 2) ---
            if (ChangeOperation::DELETE === $record->operation) {
                $object['cannot_be_recreated_because'] = ChangeSet::deletionReason($record);
            }
            if (ChangeOperation::DELETE_UNDOABLE === $record->operation && [] !== DeletionSnapshot::notRestored($record->payload)) {
                $object['not_restored_by_undo'] = DeletionSnapshot::notRestored($record->payload);
            }
            $objects[] = $object;
        }

        return [
            'change_id' => $set->id,
            'date' => $set->date,
            'tool' => $set->tool,
            'employee' => $set->employeeName,
            'connection' => $set->tokenName,
            'status' => $set->status,
            'undoable' => $set->isUndoable(),
            'not_undoable_because' => $set->blocker(),
            'reverts_change_id' => $set->revertsId,
            'reverted_by_change_id' => $set->revertedById,
            'object_count' => $set->objectCount,
            'objects' => $objects,
        ];
    }

    /**
     * Hides the values of the preview when the change touched personal data or secrets, and cuts long texts.
     *
     * @param array{change_id: int, can_revert: bool, blocker: string|null, later_change_ids: list<int>, objects: list<array<string, mixed>>} $preview
     *
     * @return array{change_id: int, can_revert: bool, blocker: string|null, later_change_ids: list<int>, objects: list<array<string, mixed>>}
     */
    public static function preview(array $preview, bool $showValues, bool $showPersonal = false): array
    {
        foreach ($preview['objects'] as $index => $object) {
            $preview['objects'][$index]['label'] = self::label((string) ($object['type'] ?? ''), (string) ($object['label'] ?? ''), $showPersonal);
        }
        foreach ($preview['objects'] as $index => $object) {
            $type = (string) ($object['type'] ?? '');
            // A customer or an address holds personal data in every field, whatever tool wrote it.
            $shown = $showValues && ($showPersonal || !self::isPersonal($type))
                && ('Configuration' !== $type || self::isOwnSetting((string) $object['label']));
            foreach (['fields', 'conflicts'] as $list) {
                foreach (is_array($object[$list] ?? null) ? $object[$list] : [] as $position => $entry) {
                    foreach (['now', 'restored', 'expected', 'current'] as $key) {
                        if (is_array($entry) && array_key_exists($key, $entry)) {
                            $preview['objects'][$index][$list][$position][$key] = $shown ? self::cut($entry[$key]) : self::HIDDEN;
                        }
                    }
                }
            }
        }

        return $preview;
    }

    /**
     * The values of preview objects cut as the answer shows them (masking aside).
     *
     * @param list<array<string, mixed>> $objects
     *
     * @return list<array<string, mixed>>
     */
    public static function cutValues(array $objects): array
    {
        foreach ($objects as $index => $object) {
            foreach (['fields', 'conflicts'] as $list) {
                foreach (is_array($object[$list] ?? null) ? $object[$list] : [] as $position => $entry) {
                    foreach (['now', 'restored', 'expected', 'current'] as $key) {
                        if (is_array($entry) && array_key_exists($key, $entry)) {
                            $objects[$index][$list][$position][$key] = self::cut($entry[$key]);
                        }
                    }
                }
            }
        }

        return $objects;
    }

    /**
     * What a stock movement or a module switch did, beyond the field name (phase 2).
     *
     * @return array<string, mixed>
     */
    private static function details(ChangeRecord $record): array
    {
        if (ChangeOperation::STOCK === $record->operation) {
            return ['stock' => [
                'product_id' => (int) ($record->payload['id_product'] ?? 0),
                'combination_id' => (int) ($record->payload['id_product_attribute'] ?? 0),
                'delta' => (int) ($record->payload['delta'] ?? 0),
            ]];
        }
        if (ChangeOperation::MODULE === $record->operation) {
            $after = is_array($record->payload['active_after'] ?? null) ? $record->payload['active_after'] : [];
            $shops = [];
            foreach ($after as $idShop => $active) {
                $shops[] = ['id_shop' => (int) $idShop, 'active' => (bool) $active];
            }

            return ['module' => ['name' => (string) ($record->payload['name'] ?? $record->label), 'shops' => $shops]];
        }

        return [];
    }

    /**
     * Also masks the rows stored before the labels stopped carrying names.
     */
    public static function label(string $type, string $label, bool $showPersonal): string
    {
        return $showPersonal || '' === $label || !self::isPersonal($type) ? $label : self::HIDDEN;
    }

    private static function isOwnSetting(string $key): bool
    {
        return in_array(strtoupper($key), self::OWN_SETTINGS, true);
    }

    private static function isPersonal(string $type): bool
    {
        return in_array(substr((string) strrchr('\\' . $type, '\\'), 1), self::PERSONAL_TYPES, true);
    }

    private static function cut(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::cut($item), $value);
        }
        if (!is_string($value) || mb_strlen($value) <= self::MAX_VALUE_LENGTH) {
            return $value;
        }

        return mb_substr($value, 0, self::MAX_VALUE_LENGTH) . '…';
    }
}
