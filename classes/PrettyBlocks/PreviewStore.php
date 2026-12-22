<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Db;

/**
 * Drafts of a PrettyBlocks zone made by pb_preview, rendered by the "preview" front controller.
 *
 * A draft never touches ps_prettyblocks: it holds the blocks of the zone as they would be after
 * the change. Its link is the only key (like a pre-signed URL): only the SHA-256 of the key is
 * stored, a draft lasts one hour and dies with the connection that made it (PreviewAccess).
 *
 * @phpstan-type Draft array{id_shop: int, id_lang: int, id_token: int, zone: string, blocks: list<array<string, mixed>>, expires_at: \DateTimeImmutable}
 */
class PreviewStore
{
    public const TABLE = 'mintymcpserver_pb_preview';
    public const LIFETIME_SECONDS = 3600;
    /** Drafts kept per connection: the oldest go first. */
    private const KEPT_PER_CONNECTION = 20;
    private const KEY_PATTERN = '~^[a-f0-9]{48}$~';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now
     */
    public function __construct(?\Closure $now = null)
    {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    /**
     * @param list<array<string, mixed>> $blocks the zone as it would be, in display order
     *
     * @return array{key: string, expires_at: \DateTimeImmutable}
     *
     * @throws \RuntimeException|\JsonException when the draft could not be saved
     */
    public function save(int $idShop, int $idLang, int $idEmployee, int $idToken, string $zone, array $blocks): array
    {
        $now = ($this->now)();
        $this->purge($idToken, $now);

        $key = bin2hex(random_bytes(24));
        $expiresAt = $now->modify(sprintf('+%d seconds', self::LIFETIME_SECONDS));
        $saved = Db::getInstance()->insert(self::TABLE, [
            'key_hash' => hash('sha256', $key),
            'id_shop' => $idShop,
            'id_lang' => $idLang,
            'id_employee' => $idEmployee,
            'id_mintymcpserver_token' => $idToken,
            'zone_name' => pSQL($zone),
            'blocks' => pSQL(json_encode($blocks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true),
            'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
            'date_add' => $now->format('Y-m-d H:i:s'),
        ]);
        if (!$saved) {
            throw new \RuntimeException('The preview could not be saved: ' . Db::getInstance()->getMsgError());
        }

        return ['key' => $key, 'expires_at' => $expiresAt];
    }

    /**
     * The draft a link opens, or null when it does not exist, has expired or belongs to another shop.
     *
     * @return Draft|null
     */
    public function find(string $key, int $idShop): ?array
    {
        if (1 !== preg_match(self::KEY_PATTERN, $key)) {
            return null;
        }
        $row = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `key_hash` = "' . pSQL(hash('sha256', $key)) . '"',
            false
        );
        if (!is_array($row) || [] === $row || (int) $row['id_shop'] !== $idShop) {
            return null;
        }
        $expiresAt = new \DateTimeImmutable((string) $row['expires_at']);
        if ($expiresAt <= ($this->now)()) {
            return null;
        }
        try {
            $blocks = json_decode((string) $row['blocks'], true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($blocks) || !array_is_list($blocks)) {
            return null;
        }

        return [
            'id_shop' => (int) $row['id_shop'],
            'id_lang' => (int) $row['id_lang'],
            'id_token' => (int) $row['id_mintymcpserver_token'],
            'zone' => (string) $row['zone_name'],
            'blocks' => array_values(array_filter($blocks, 'is_array')),
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Names a draft without giving access to it: the start of the stored hash. The preview page keeps it in
     * its URL once the key is in a cookie.
     */
    public static function reference(string $key): string
    {
        return substr(hash('sha256', $key), 0, 16);
    }

    /**
     * Removes the expired drafts, and the oldest of the connection beyond what it may keep.
     */
    private function purge(int $idToken, \DateTimeImmutable $now): void
    {
        $db = Db::getInstance();
        $db->delete(self::TABLE, '`expires_at` <= "' . pSQL($now->format('Y-m-d H:i:s')) . '"');
        $kept = $db->executeS(
            'SELECT `id_pb_preview` FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_mintymcpserver_token` = ' . $idToken
            . ' ORDER BY `id_pb_preview` DESC LIMIT ' . (self::KEPT_PER_CONNECTION - 1),
            true,
            false
        );
        if (!is_array($kept) || count($kept) < self::KEPT_PER_CONNECTION - 1) {
            return;
        }
        $oldestKept = min(array_map(static fn (array $row): int => (int) $row['id_pb_preview'], $kept));
        $db->delete(self::TABLE, '`id_mintymcpserver_token` = ' . $idToken . ' AND `id_pb_preview` < ' . $oldestKept);
    }
}
