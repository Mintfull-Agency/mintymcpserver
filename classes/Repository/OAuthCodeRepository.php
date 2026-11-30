<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

use Mintfull\MintyMcpServer\Dto\OAuthCode;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;

class OAuthCodeRepository
{
    public const TABLE = 'mintymcpserver_oauth_code';

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @param list<RightInterface> $scopes
     */
    public function create(
        string $codeHash,
        int $idClient,
        int $idEmployee,
        int $idShop,
        array $scopes,
        string $redirectUri,
        string $codeChallenge,
        ?string $resource,
        \DateTimeImmutable $expiresAt,
    ): void {
        // Written through ObjectModel so that PrestaShop validation and actionObject* hooks run.
        $code = new \MintyMcpServerOAuthCode();
        $code->code_hash = $codeHash;
        $code->id_mintymcpserver_oauth_client = $idClient;
        $code->id_employee = $idEmployee;
        $code->id_shop = $idShop;
        $code->scopes = (string) json_encode(RightCatalog::ids($scopes));
        $code->redirect_uri = $redirectUri;
        $code->code_challenge = $codeChallenge;
        $code->resource = $resource;
        $code->expires_at = $expiresAt->format('Y-m-d H:i:s');

        if (!$code->add(true, true)) {
            throw new \RuntimeException('PrestaShop refused to store the authorization code: ' . $this->db->getMsgError());
        }
    }

    public function findByHash(string $codeHash): ?OAuthCode
    {
        $row = $this->db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `code_hash` = \'' . pSQL($codeHash) . '\''
        );
        if (!is_array($row) || [] === $row) {
            return null;
        }

        $scopes = json_decode((string) $row['scopes'], true);

        return new OAuthCode(
            (int) $row['id_mintymcpserver_oauth_code'],
            (int) $row['id_mintymcpserver_oauth_client'],
            (int) $row['id_employee'],
            (int) $row['id_shop'],
            RightCatalog::resolve(is_array($scopes) ? $scopes : []),
            (string) $row['redirect_uri'],
            (string) $row['code_challenge'],
            isset($row['resource']) && '' !== $row['resource'] ? (string) $row['resource'] : null,
            new \DateTimeImmutable((string) $row['expires_at']),
            null !== $row['used_at'] && '' !== $row['used_at'],
            isset($row['id_mintymcpserver_token']) ? (int) $row['id_mintymcpserver_token'] : null,
        );
    }

    /**
     * Marks the code as used. Compare-and-swap (which ObjectModel cannot express): when two token
     * requests race with the same code, only one of them gets true.
     */
    public function consume(int $idCode): bool
    {
        $updated = $this->db->update(
            self::TABLE,
            ['used_at' => date('Y-m-d H:i:s')],
            '`id_mintymcpserver_oauth_code` = ' . (int) $idCode . ' AND `used_at` IS NULL'
        );

        return $updated && 1 === (int) $this->db->Affected_Rows();
    }

    public function linkToken(int $idCode, int $idToken): void
    {
        $code = new \MintyMcpServerOAuthCode($idCode);
        if (\Validate::isLoadedObject($code)) {
            $code->id_mintymcpserver_token = $idToken;
            $code->update();
        }
    }

    /**
     * Bulk housekeeping DELETE of codes expired for more than a day (kept that long to detect replays).
     */
    public function purgeExpired(): void
    {
        $this->db->execute(
            'DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `expires_at` < DATE_SUB(NOW(), INTERVAL 1 DAY)'
        );
    }
}
