<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Db;
use DbQuery;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Keeps what a block held before each write, so a change can be undone.
 */
class RevisionStore
{
    public const TABLE = 'mintymcpserver_block_revision';
    private const KEPT_PER_BLOCK = 20;

    public function __construct(private readonly ?ModuleLogger $logger = null)
    {
    }

    /**
     * Saves the block as it is BEFORE a write. A write must not go on without it: a failed
     * snapshot throws, so the caller stops before changing anything.
     *
     * @param array<string, mixed> $row the block as stored BEFORE the write
     *
     * @throws ToolException when the revision could not be saved
     */
    public function snapshot(int $idShop, array $row, string $tool): void
    {
        $idBlock = (int) $row['id_prettyblocks'];
        $cause = null;
        try {
            $saved = Db::getInstance()->insert(self::TABLE, [
                'id_prettyblocks' => $idBlock,
                'id_shop' => $idShop,
                'config' => pSQL((string) ($row['config'] ?? ''), true),
                'state' => pSQL((string) ($row['state'] ?? ''), true),
                // Placement too: a deleted block is recreated from it.
                'code' => pSQL((string) ($row['code'] ?? '')),
                'name' => pSQL((string) ($row['name'] ?? '')),
                'zone_name' => pSQL((string) ($row['zone_name'] ?? '')),
                'id_lang' => (int) ($row['id_lang'] ?? 0),
                'template' => pSQL((string) ($row['template'] ?? ''), true),
                'default_params' => pSQL((string) ($row['default_params'] ?? ''), true),
                'tool' => pSQL($tool),
                'date_add' => date('Y-m-d H:i:s'),
            ]);
            if (!$saved) {
                $cause = Db::getInstance()->getMsgError();
            }
        } catch (\Throwable $e) {
            $saved = false;
            $cause = $e->getMessage();
        }
        if (!$saved) {
            $this->logger?->error(sprintf('%s: block revision could not be saved: %s', $tool, (string) $cause), [
                'tool' => $tool,
                'id_shop' => $idShop,
                'id_block' => $idBlock,
            ]);

            throw new ToolException(
                sprintf('Block %d: the previous version could not be saved, nothing was changed.', $idBlock),
                'Try again later. If it happens again, ask the shop administrator to check the module logs (the revision table may be missing).'
            );
        }

        $oldest = (new DbQuery())
            ->select('id_revision')
            ->from(self::TABLE)
            ->where('id_shop = ' . $idShop)
            ->where('id_prettyblocks = ' . $idBlock)
            ->orderBy('id_revision DESC')
            ->limit(1, self::KEPT_PER_BLOCK);
        // executeS, not getValue: getValue appends its own LIMIT 1 to the query.
        $rows = Db::getInstance()->executeS($oldest);
        $threshold = is_array($rows) && isset($rows[0]) ? (int) $rows[0]['id_revision'] : 0;
        if ($threshold > 0) {
            Db::getInstance()->delete(
                self::TABLE,
                'id_shop = ' . $idShop . ' AND id_prettyblocks = ' . $idBlock . ' AND id_revision <= ' . $threshold
            );
        }
    }

    /**
     * @param string|null $code when given, only the revisions of a block of this type (the block
     *                          currently holding the id); revisions without a type are kept
     *
     * @return list<array{revision_id: int, date: string, tool: string}>
     */
    public function forBlock(int $idShop, int $idBlock, ?string $code = null): array
    {
        $query = (new DbQuery())
            ->select('id_revision, date_add, tool')
            ->from(self::TABLE)
            ->where('id_shop = ' . $idShop)
            ->where('id_prettyblocks = ' . $idBlock)
            ->orderBy('id_revision DESC');
        if (null !== $code) {
            $query->where('(code = "' . pSQL($code) . '" OR code = "")');
        }
        $rows = Db::getInstance()->executeS($query);

        $revisions = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $revisions[] = [
                'revision_id' => (int) $row['id_revision'],
                'date' => (string) $row['date_add'],
                'tool' => (string) $row['tool'],
            ];
        }

        return $revisions;
    }

    /**
     * @return array{id_prettyblocks: int, config: string, state: string, code: string, name: string, zone_name: string, id_lang: int, template: string, default_params: string}|null
     */
    public function find(int $idShop, int $idRevision): ?array
    {
        $query = (new DbQuery())
            ->select('id_prettyblocks, config, state, code, name, zone_name, id_lang, template, default_params')
            ->from(self::TABLE)
            ->where('id_shop = ' . $idShop)
            ->where('id_revision = ' . $idRevision);
        $row = Db::getInstance()->getRow($query, false);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id_prettyblocks' => (int) $row['id_prettyblocks'],
            'config' => (string) $row['config'],
            'state' => (string) $row['state'],
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'zone_name' => (string) $row['zone_name'],
            'id_lang' => (int) $row['id_lang'],
            'template' => (string) $row['template'],
            'default_params' => (string) $row['default_params'],
        ];
    }
}
