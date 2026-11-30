<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;

class TokenRepository
{
    public const TABLE = 'mintymcpserver_token';

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @param list<RightInterface> $scopes
     * @param list<string> $allowedIps
     */
    public function create(
        int $idEmployee,
        int $idShop,
        string $name,
        string $prefix,
        string $hash,
        array $scopes,
        array $allowedIps,
        ?\DateTimeImmutable $expiresAt,
    ): int {
        // Written through ObjectModel so that PrestaShop validation and actionObject* hooks run.
        $token = new \MintyMcpServerToken();
        $token->id_employee = $idEmployee;
        $token->id_shop = $idShop;
        $token->name = $name;
        $token->token_prefix = $prefix;
        $token->token_hash = $hash;
        $token->scopes = (string) json_encode(RightCatalog::ids($scopes));
        $token->allowed_ips = [] === $allowedIps ? null : implode(',', $allowedIps);
        $token->expires_at = null === $expiresAt ? null : $expiresAt->format('Y-m-d H:i:s');

        if (!$token->add(true, true)) {
            throw new \RuntimeException('PrestaShop refused to store the MCP token: ' . $this->db->getMsgError());
        }

        return (int) $token->id;
    }

    /**
     * Stores the connection created when an employee approves an OAuth client.
     *
     * @param list<RightInterface> $scopes
     */
    public function createOAuthConnection(
        int $idEmployee,
        int $idShop,
        string $name,
        int $idClient,
        array $scopes,
        string $accessHash,
        \DateTimeImmutable $accessExpiresAt,
        string $refreshHash,
        ?\DateTimeImmutable $expiresAt,
    ): int {
        $token = new \MintyMcpServerToken();
        $token->id_employee = $idEmployee;
        $token->id_shop = $idShop;
        $token->name = $name;
        $token->token_prefix = 'OAuth';
        $token->token_hash = $accessHash;
        $token->scopes = (string) json_encode(RightCatalog::ids($scopes));
        $token->allowed_ips = null;
        $token->expires_at = null === $expiresAt ? null : $expiresAt->format('Y-m-d H:i:s');
        $token->source = Token::SOURCE_OAUTH;
        $token->id_mintymcpserver_oauth_client = $idClient;
        $token->access_expires_at = $accessExpiresAt->format('Y-m-d H:i:s');
        $token->refresh_hash = $refreshHash;
        $token->previous_refresh_hash = null;

        if (!$token->add(true, true)) {
            throw new \RuntimeException('PrestaShop refused to store the OAuth connection: ' . $this->db->getMsgError());
        }

        return (int) $token->id;
    }

    /**
     * Replaces the access and refresh tokens of an OAuth connection.
     *
     * Compare-and-swap on the current refresh hash, which ObjectModel cannot express: two concurrent
     * requests with the same refresh token must not both succeed. Returns false when another request won.
     *
     * @param list<RightInterface>|null $scopes narrowed scopes, null to keep them
     */
    public function rotateOAuthTokens(
        int $idToken,
        string $currentRefreshHash,
        string $accessHash,
        \DateTimeImmutable $accessExpiresAt,
        string $refreshHash,
        ?array $scopes,
    ): bool {
        $data = [
            'token_hash' => pSQL($accessHash),
            'access_expires_at' => $accessExpiresAt->format('Y-m-d H:i:s'),
            'refresh_hash' => pSQL($refreshHash),
            'previous_refresh_hash' => pSQL($currentRefreshHash),
        ];
        if (null !== $scopes) {
            $data['scopes'] = pSQL((string) json_encode(RightCatalog::ids($scopes)));
        }

        $updated = $this->db->update(
            self::TABLE,
            $data,
            '`id_mintymcpserver_token` = ' . (int) $idToken
            . ' AND `refresh_hash` = \'' . pSQL($currentRefreshHash) . '\' AND `revoked_at` IS NULL'
        );

        return $updated && 1 === (int) $this->db->Affected_Rows();
    }

    public function findByRefreshHash(string $hash): ?Token
    {
        $row = $this->db->getRow($this->baseSelect() . ' WHERE t.`refresh_hash` = \'' . pSQL($hash) . '\'');

        return is_array($row) && [] !== $row ? $this->hydrate($row) : null;
    }

    /**
     * Connection whose refresh token was already rotated away: presenting it again means it leaked.
     */
    public function findByPreviousRefreshHash(string $hash): ?Token
    {
        $row = $this->db->getRow($this->baseSelect() . ' WHERE t.`previous_refresh_hash` = \'' . pSQL($hash) . '\'');

        return is_array($row) && [] !== $row ? $this->hydrate($row) : null;
    }

    public function findByHash(string $hash): ?Token
    {
        $row = $this->db->getRow(
            'SELECT t.* FROM `' . _DB_PREFIX_ . self::TABLE . '` t'
            . ' WHERE t.`token_hash` = \'' . pSQL($hash) . '\''
        );

        return is_array($row) && [] !== $row ? $this->hydrate($row) : null;
    }

    public function findById(int $idToken): ?Token
    {
        $row = $this->db->getRow($this->baseSelect() . ' WHERE t.`id_mintymcpserver_token` = ' . (int) $idToken);

        return is_array($row) && [] !== $row ? $this->hydrate($row) : null;
    }

    /**
     * @param int|null $idEmployee null lists the tokens of every employee (super admin view)
     *
     * @return list<Token>
     */
    public function findByEmployeeAndShop(?int $idEmployee, int $idShop): array
    {
        $sql = $this->baseSelect() . ' WHERE t.`id_shop` = ' . (int) $idShop;
        if (null !== $idEmployee) {
            $sql .= ' AND t.`id_employee` = ' . (int) $idEmployee;
        }
        $sql .= ' ORDER BY t.`revoked_at` IS NULL DESC, t.`date_add` DESC LIMIT 500';

        $rows = $this->db->executeS($sql);

        return is_array($rows) ? array_map(fn (array $row): Token => $this->hydrate($row), $rows) : [];
    }

    /**
     * Targeted conditional UPDATE, not ObjectModel::update(): saving a whole row loaded earlier could
     * overwrite a concurrent rotation, and a concurrent full-row save could bring a revoked token back.
     * The actionObjectMintyMcpServerTokenUpdateAfter hook is still fired for listeners.
     */
    public function revoke(int $idToken, int $idEmployeeRevoker): bool
    {
        $updated = $this->db->update(
            self::TABLE,
            ['revoked_at' => date('Y-m-d H:i:s'), 'id_employee_revoker' => $idEmployeeRevoker],
            '`id_mintymcpserver_token` = ' . (int) $idToken . ' AND `revoked_at` IS NULL'
        );
        if (!$updated || 1 !== (int) $this->db->Affected_Rows()) {
            return false;
        }

        \Hook::exec('actionObjectMintyMcpServerTokenUpdateAfter', ['object' => new \MintyMcpServerToken($idToken)]);

        return true;
    }

    /**
     * Revokes every active token of an employee (used when an employee is deleted).
     */
    public function revokeAllForEmployee(int $idEmployee): bool
    {
        $ids = $this->db->executeS(
            'SELECT `id_mintymcpserver_token` FROM `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' WHERE `id_employee` = ' . (int) $idEmployee . ' AND `revoked_at` IS NULL'
        );

        $result = true;
        foreach (is_array($ids) ? $ids : [] as $row) {
            $result = $this->revoke((int) $row['id_mintymcpserver_token'], 0) && $result;
        }

        return $result;
    }

    /**
     * Records the last use, at most once a minute per token to spare writes.
     */
    public function touch(Token $token, string $ip): void
    {
        $now = new \DateTimeImmutable();
        if (null !== $token->lastUsedAt
            && $token->lastUsedIp === $ip
            && $now->getTimestamp() - $token->lastUsedAt->getTimestamp() < 60
        ) {
            return;
        }

        // Only these two columns: a full-row save here would undo a revocation or a refresh rotation
        // committed while the MCP request runs. High-frequency bookkeeping, no object hook.
        $this->db->update(
            self::TABLE,
            ['last_used_at' => $now->format('Y-m-d H:i:s'), 'last_used_ip' => pSQL(substr($ip, 0, 45))],
            '`id_mintymcpserver_token` = ' . (int) $token->id
        );
    }

    private function baseSelect(): string
    {
        return 'SELECT t.*, CONCAT(e.`firstname`, \' \', e.`lastname`) AS employee_name, c.`client_name`'
            . ' FROM `' . _DB_PREFIX_ . self::TABLE . '` t'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON (e.`id_employee` = t.`id_employee`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'mintymcpserver_oauth_client` c'
            . ' ON (c.`id_mintymcpserver_oauth_client` = t.`id_mintymcpserver_oauth_client`)';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Token
    {
        $scopes = json_decode((string) $row['scopes'], true);

        return new Token(
            (int) $row['id_mintymcpserver_token'],
            (int) $row['id_employee'],
            (int) $row['id_shop'],
            (string) $row['name'],
            (string) $row['token_prefix'],
            RightCatalog::resolve(is_array($scopes) ? $scopes : []),
            array_values(array_filter(explode(',', (string) ($row['allowed_ips'] ?? '')))),
            self::date($row['expires_at'] ?? null),
            self::date($row['last_used_at'] ?? null),
            isset($row['last_used_ip']) ? (string) $row['last_used_ip'] : null,
            self::date($row['revoked_at'] ?? null),
            self::date($row['date_add']) ?? new \DateTimeImmutable(),
            isset($row['employee_name']) ? (string) $row['employee_name'] : null,
            Token::SOURCE_OAUTH === ($row['source'] ?? null) ? Token::SOURCE_OAUTH : Token::SOURCE_MANUAL,
            isset($row['id_mintymcpserver_oauth_client']) ? (int) $row['id_mintymcpserver_oauth_client'] : null,
            self::date($row['access_expires_at'] ?? null),
            isset($row['client_name']) ? (string) $row['client_name'] : null,
        );
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || '' === $value || str_starts_with($value, '0000')) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value);

        return false === $date ? null : $date;
    }
}
