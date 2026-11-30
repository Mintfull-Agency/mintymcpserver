<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Db;
use DbQuery;

/**
 * Reads and writes ps_prettyblocks. Every query is bound to one shop.
 */
class BlockRepository
{
    private const TABLE = 'prettyblocks';
    private const COLUMNS = 'id_prettyblocks, instance_id, code, name, zone_name, position, template, default_params, id_lang, config, state';

    /**
     * @return list<array{zone: string, blocks: int}>
     */
    public function zones(int $idShop, int $idLang, ?string $search, int $limit, int $offset): array
    {
        $query = $this->scoped($idShop, $idLang, $search)
            ->select('zone_name, COUNT(*) AS blocks')
            ->groupBy('zone_name')
            ->orderBy('zone_name ASC')
            ->limit($limit, $offset);

        $zones = [];
        foreach ($this->rows($query) as $row) {
            $zones[] = ['zone' => (string) $row['zone_name'], 'blocks' => (int) $row['blocks']];
        }

        return $zones;
    }

    public function countZones(int $idShop, int $idLang, ?string $search): int
    {
        $query = $this->scoped($idShop, $idLang, $search)->select('COUNT(DISTINCT zone_name)');

        return (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue($query, false);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function byZone(int $idShop, int $idLang, string $zone): array
    {
        $query = $this->scoped($idShop, $idLang, null)
            ->select(self::COLUMNS)
            ->where('zone_name = "' . pSQL($zone) . '"')
            ->orderBy('position ASC, id_prettyblocks ASC');

        return $this->rows($query);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $idShop, int $idBlock): ?array
    {
        $query = (new DbQuery())
            ->select(self::COLUMNS)
            ->from(self::TABLE)
            ->where('id_shop = ' . $idShop)
            ->where('id_prettyblocks = ' . $idBlock);

        return $this->rows($query)[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function page(int $idShop, int $idLang, ?string $search, int $limit, int $offset): array
    {
        $query = $this->scoped($idShop, $idLang, $search)
            ->select(self::COLUMNS)
            ->orderBy('zone_name ASC, position ASC, id_prettyblocks ASC')
            ->limit($limit, $offset);

        return $this->rows($query);
    }

    public function count(int $idShop, int $idLang, ?string $search): int
    {
        $query = $this->scoped($idShop, $idLang, $search)->select('COUNT(*)');

        return (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue($query, false);
    }

    /**
     * @param string|null $name custom name of the block in the editor, left as stored when null
     */
    public function updateContent(int $idShop, int $idBlock, string $config, string $state, ?string $name = null): bool
    {
        $data = ['config' => pSQL($config, true), 'state' => pSQL($state, true), 'date_upd' => date('Y-m-d H:i:s')];
        if (null !== $name && '' !== $name) {
            $data['name'] = pSQL($name);
        }

        return Db::getInstance()->update(self::TABLE, $data, 'id_shop = ' . $idShop . ' AND id_prettyblocks = ' . $idBlock);
    }

    /**
     * Inserts a block, the way PrettyBlocks' registerBlockToZone() does.
     *
     * @return int the new block id
     */
    public function insert(int $idShop, int $idLang, string $zone, string $code, string $config, string $state, ?int $idBlock = null, string $template = '', string $defaultParams = '', ?string $name = null): int
    {
        $max = Db::getInstance()->getValue(
            'SELECT MAX(position) FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_shop = ' . $idShop
            . ' AND id_lang = ' . $idLang . ' AND zone_name = "' . pSQL($zone) . '"',
            false
        );
        $now = date('Y-m-d H:i:s');
        $data = [
            'instance_id' => pSQL(uniqid()),
            'code' => pSQL($code),
            'name' => pSQL($name ?? $code),
            'zone_name' => pSQL($zone),
            'position' => (int) $max + 1,
            'template' => pSQL($template, true),
            'default_params' => pSQL($defaultParams, true),
            'config' => pSQL($config, true),
            // Never an empty string: PrettyBlocks iterates the decoded value unguarded.
            'state' => pSQL('' === $state ? '[]' : $state, true),
            'id_shop' => $idShop,
            'id_lang' => $idLang,
            'date_add' => $now,
            'date_upd' => $now,
        ];
        if (null !== $idBlock) {
            $data['id_prettyblocks'] = $idBlock;
        }
        if (!Db::getInstance()->insert(self::TABLE, $data)) {
            throw new \RuntimeException('The block could not be created.');
        }

        return $idBlock ?? (int) Db::getInstance()->Insert_ID();
    }

    /**
     * Deletes a block and the legacy configuration keys PrettyBlocks' own delete() removes.
     */
    public function delete(int $idShop, int $idBlock): bool
    {
        $deleted = Db::getInstance()->delete(self::TABLE, 'id_shop = ' . $idShop . ' AND id_prettyblocks = ' . $idBlock);
        Db::getInstance()->delete(
            'configuration',
            'name LIKE "' . $idBlock . '\\_%\\_CONFIG" OR name IN ("' . $idBlock . '_DEFAULT_PARAMS", "' . $idBlock . '_TEMPLATE")'
        );

        return $deleted;
    }

    /**
     * Whether the zone holds blocks in any language of the shop.
     */
    public function zoneUsed(int $idShop, string $zone): bool
    {
        return (bool) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_shop = ' . $idShop . ' AND zone_name = "' . pSQL($zone) . '"'
        );
    }

    /**
     * Block ids of a zone, in display order.
     *
     * @return list<int>
     */
    public function idsInZone(int $idShop, int $idLang, string $zone): array
    {
        return array_map(static fn (array $row): int => (int) $row['id_prettyblocks'], $this->byZone($idShop, $idLang, $zone));
    }

    /**
     * Numbers the blocks 1..n in the given order, moving them into the zone, as the editor does.
     *
     * @param list<int> $ids
     */
    public function arrange(int $idShop, string $zone, array $ids): void
    {
        foreach (array_values($ids) as $index => $idBlock) {
            Db::getInstance()->update(
                self::TABLE,
                ['position' => $index + 1, 'zone_name' => pSQL($zone), 'date_upd' => date('Y-m-d H:i:s')],
                'id_shop = ' . $idShop . ' AND id_prettyblocks = ' . (int) $idBlock
            );
        }
    }

    /**
     * Block types of each zone holding blocks in a language, in display order.
     *
     * @return array<string, list<string>> zone => block codes
     */
    public function zoneCodes(int $idShop, int $idLang, ?string $search): array
    {
        $query = $this->scoped($idShop, $idLang, $search)
            ->select('zone_name, code')
            ->orderBy('zone_name ASC, position ASC, id_prettyblocks ASC');

        $codes = [];
        foreach ($this->rows($query) as $row) {
            $codes[(string) $row['zone_name']][] = (string) $row['code'];
        }

        return $codes;
    }

    /**
     * Duplicates the blocks of a zone into another language of the same shop, after the
     * blocks the target zone already holds.
     *
     * @param string|null $skipCode blocks of this type are not copied (the native description
     *                              block the target zone already has)
     */
    public function copyZone(int $idShop, string $zone, int $fromLang, int $toLang, ?string $skipCode = null): int
    {
        $query = $this->scoped($idShop, $fromLang, null)
            ->select('code, name, zone_name, position, template, default_params, config, state')
            ->where('zone_name = "' . pSQL($zone) . '"')
            ->orderBy('position ASC, id_prettyblocks ASC');
        $offset = (int) Db::getInstance()->getValue(
            'SELECT MAX(position) FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE id_shop = ' . $idShop
            . ' AND id_lang = ' . $toLang . ' AND zone_name = "' . pSQL($zone) . '"',
            false
        );

        $now = date('Y-m-d H:i:s');
        $copied = 0;
        foreach ($this->rows($query) as $row) {
            if (null !== $skipCode && (string) $row['code'] === $skipCode) {
                continue;
            }
            $inserted = Db::getInstance()->insert(self::TABLE, [
                'instance_id' => pSQL(uniqid()),
                'code' => pSQL((string) $row['code']),
                'name' => pSQL((string) $row['name']),
                'zone_name' => pSQL((string) $row['zone_name']),
                'position' => $offset + $copied + 1,
                'template' => pSQL((string) $row['template'], true),
                'default_params' => pSQL((string) $row['default_params'], true),
                'config' => pSQL((string) $row['config'], true),
                // Never an empty string: PrettyBlocks iterates the decoded value unguarded.
                'state' => pSQL('' === (string) $row['state'] ? '[]' : (string) $row['state'], true),
                'id_shop' => $idShop,
                'id_lang' => $toLang,
                'date_add' => $now,
                'date_upd' => $now,
            ]);
            $copied += $inserted ? 1 : 0;
        }

        return $copied;
    }

    private function scoped(int $idShop, int $idLang, ?string $search): DbQuery
    {
        $query = (new DbQuery())
            ->from(self::TABLE)
            ->where('id_shop = ' . $idShop)
            ->where('id_lang = ' . $idLang);

        if (null !== $search && '' !== $search) {
            $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where('zone_name LIKE "%' . pSQL($like) . '%"');
        }

        return $query;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(DbQuery $query): array
    {
        $rows = Db::getInstance(_PS_USE_SQL_SLAVE_)->executeS($query);

        return is_array($rows) ? array_values($rows) : [];
    }
}
