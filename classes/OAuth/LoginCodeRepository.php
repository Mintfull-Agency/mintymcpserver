<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

/**
 * Codes e-mailed at OAuth login (table mintymcpserver_login_code). A row is found by the hash of
 * the random challenge kept in the login cookie, and holds a keyed hash of the code, never the code.
 * Attempts and verification are compare-and-swap updates: parallel requests cannot try more codes
 * than allowed, nor use one code twice.
 */
class LoginCodeRepository
{
    public const TABLE = 'mintymcpserver_login_code';

    public function __construct(private readonly \Db $db)
    {
    }

    public function create(string $challengeHash, string $codeHash, int $idEmployee, int $idShop, int $expiresAt, int $now): int
    {
        $inserted = $this->db->insert(self::TABLE, [
            'challenge_hash' => pSQL($challengeHash),
            'code_hash' => pSQL($codeHash),
            'id_employee' => (int) $idEmployee,
            'id_shop' => (int) $idShop,
            'attempts' => 0,
            'sends' => 1,
            'expires_at' => pSQL(date('Y-m-d H:i:s', $expiresAt)),
            'last_sent_at' => pSQL(date('Y-m-d H:i:s', $now)),
            'date_add' => pSQL(date('Y-m-d H:i:s', $now)),
        ]);
        if (!$inserted) {
            throw new \RuntimeException('The login code could not be stored: ' . $this->db->getMsgError());
        }

        return (int) $this->db->Insert_ID();
    }

    public function findByChallenge(string $challengeHash): ?LoginCode
    {
        $row = $this->db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `challenge_hash` = \'' . pSQL($challengeHash) . '\''
        );
        if (!is_array($row) || [] === $row) {
            return null;
        }

        return new LoginCode(
            (int) $row['id_mintymcpserver_login_code'],
            (int) $row['id_employee'],
            (int) $row['id_shop'],
            (string) $row['code_hash'],
            (int) $row['attempts'],
            (int) $row['sends'],
            (int) strtotime((string) $row['expires_at']),
            (int) strtotime((string) $row['last_sent_at']),
            null !== $row['verified_at'] && '' !== $row['verified_at'],
        );
    }

    /**
     * New code for the same login: attempts start again, the previous code stops working.
     */
    public function replaceCode(int $id, string $codeHash, int $expiresAt, int $now): bool
    {
        $updated = $this->db->execute(
            'UPDATE `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' SET `code_hash` = \'' . pSQL($codeHash) . '\', `attempts` = 0, `sends` = `sends` + 1,'
            . ' `expires_at` = \'' . pSQL(date('Y-m-d H:i:s', $expiresAt)) . '\','
            . ' `last_sent_at` = \'' . pSQL(date('Y-m-d H:i:s', $now)) . '\''
            . ' WHERE `id_mintymcpserver_login_code` = ' . (int) $id . ' AND `verified_at` IS NULL'
        );

        return $updated && 1 === (int) $this->db->Affected_Rows();
    }

    /**
     * Counts one attempt, unless the limit is already reached. False: no attempt left.
     */
    public function registerAttempt(int $id, int $maxAttempts): bool
    {
        $updated = $this->db->execute(
            'UPDATE `' . _DB_PREFIX_ . self::TABLE . '` SET `attempts` = `attempts` + 1'
            . ' WHERE `id_mintymcpserver_login_code` = ' . (int) $id
            . ' AND `attempts` < ' . (int) $maxAttempts . ' AND `verified_at` IS NULL'
        );

        return $updated && 1 === (int) $this->db->Affected_Rows();
    }

    /**
     * Spends the code. Only one of two requests posting the right code at once gets true.
     */
    public function markVerified(int $id, int $now): bool
    {
        $updated = $this->db->execute(
            'UPDATE `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' SET `verified_at` = \'' . pSQL(date('Y-m-d H:i:s', $now)) . '\', `code_hash` = \'\''
            . ' WHERE `id_mintymcpserver_login_code` = ' . (int) $id . ' AND `verified_at` IS NULL'
        );

        return $updated && 1 === (int) $this->db->Affected_Rows();
    }

    public function delete(int $id): void
    {
        $this->db->delete(self::TABLE, '`id_mintymcpserver_login_code` = ' . (int) $id);
    }

    /**
     * Codes sent to an employee since a given time, all logins together (mail flood protection).
     */
    public function countSentSince(int $idEmployee, int $since): int
    {
        return (int) $this->db->getValue(
            'SELECT COALESCE(SUM(`sends`), 0) FROM `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' WHERE `id_employee` = ' . (int) $idEmployee
            . ' AND `last_sent_at` > \'' . pSQL(date('Y-m-d H:i:s', $since)) . '\''
        );
    }

    /**
     * Rows of logins finished or abandoned for a day: they no longer serve any limit.
     */
    public function purgeExpired(int $now): void
    {
        $this->db->delete(self::TABLE, '`expires_at` < \'' . pSQL(date('Y-m-d H:i:s', $now - 86400)) . '\'');
    }
}
