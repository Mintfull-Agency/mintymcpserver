<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Confirmation;

/**
 * The confirmation tokens issued by dry runs (WriteConfirmation): only their SHA-256 hash, with the
 * hash of the arguments they confirm and the connection they belong to.
 *
 * Dates are written, read and compared in UTC, computed in PHP (never NOW(), whose time zone is the
 * session's): a local time would make a token expire at once, or last 70 minutes, across a change
 * of daylight saving time.
 */
class WriteConfirmationRepository
{
    public const TABLE = 'mintymcpserver_write_confirmation';

    public function __construct(private readonly \Db $db)
    {
    }

    public function purgeExpired(\DateTimeImmutable $now): void
    {
        $this->db->execute('DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `expires_at` < \'' . self::date($now) . '\'');
    }

    public function add(
        string $tokenHash,
        string $tool,
        string $argumentsHash,
        int $idShop,
        int $idEmployee,
        int $idToken,
        \DateTimeImmutable $now,
        \DateTimeImmutable $expiresAt,
    ): bool {
        return $this->db->insert(self::TABLE, [
            'token_hash' => pSQL($tokenHash),
            'tool' => pSQL($tool),
            'arguments_hash' => pSQL($argumentsHash),
            'id_shop' => $idShop,
            'id_employee' => $idEmployee,
            'id_mintymcpserver_token' => $idToken,
            'used' => 0,
            'expires_at' => self::date($expiresAt),
            'date_add' => self::date($now),
        ]);
    }

    /**
     * @return array{tool: string, arguments_hash: string, id_shop: int, id_employee: int, id_token: int, used: bool, expires_at: \DateTimeImmutable}|null
     */
    public function find(string $tokenHash): ?array
    {
        $row = $this->db->getRow(
            'SELECT `tool`, `arguments_hash`, `id_shop`, `id_employee`, `id_mintymcpserver_token`, `used`, `expires_at`'
            . ' FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `token_hash` = \'' . pSQL($tokenHash) . '\'',
            false
        );
        if (!is_array($row) || [] === $row) {
            return null;
        }
        $expiresAt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string) $row['expires_at'], new \DateTimeZone('UTC'));

        return [
            'tool' => (string) $row['tool'],
            'arguments_hash' => (string) $row['arguments_hash'],
            'id_shop' => (int) $row['id_shop'],
            'id_employee' => (int) $row['id_employee'],
            'id_token' => (int) $row['id_mintymcpserver_token'],
            'used' => 0 !== (int) $row['used'],
            // An unreadable date counts as expired.
            'expires_at' => false === $expiresAt ? new \DateTimeImmutable('@0') : $expiresAt,
        ];
    }

    /**
     * Compare-and-swap: marks the token used only while it is unused and not expired, so that two
     * parallel calls with the same token cannot both get it.
     *
     * @return bool true when this call consumed the token
     *
     * @phpstan-impure
     */
    public function markUsed(string $tokenHash, \DateTimeImmutable $now): bool
    {
        $updated = $this->db->update(
            self::TABLE,
            ['used' => 1, 'used_at' => self::date($now)],
            '`token_hash` = \'' . pSQL($tokenHash) . '\' AND `used` = 0 AND `expires_at` > \'' . self::date($now) . '\''
        );

        return $updated && 1 === (int) $this->db->Affected_Rows();
    }

    private static function date(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
