<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

use Mintfull\MintyMcpServer\Dto\OAuthClient;

class OAuthClientRepository
{
    public const TABLE = 'mintymcpserver_oauth_client';

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * @param list<string> $redirectUris
     */
    public function create(
        string $clientId,
        ?string $secretHash,
        string $name,
        array $redirectUris,
        string $authMethod,
        int $idShop,
        string $ip,
    ): OAuthClient {
        // Written through ObjectModel so that PrestaShop validation and actionObject* hooks run.
        $client = new \MintyMcpServerOAuthClient();
        $client->client_id = $clientId;
        $client->client_secret_hash = $secretHash;
        $client->client_name = $name;
        $client->redirect_uris = (string) json_encode($redirectUris, JSON_UNESCAPED_SLASHES);
        $client->auth_method = $authMethod;
        $client->id_shop = $idShop;
        $client->registration_ip = substr($ip, 0, 45);

        if (!$client->add(true, true)) {
            throw new \RuntimeException('PrestaShop refused to store the OAuth client: ' . $this->db->getMsgError());
        }

        return new OAuthClient((int) $client->id, $clientId, $secretHash, $name, $redirectUris, $authMethod, $idShop);
    }

    public function findByClientId(string $clientId): ?OAuthClient
    {
        if ('' === $clientId || strlen($clientId) > 64) {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `client_id` = \'' . pSQL($clientId) . '\''
        );

        return is_array($row) && [] !== $row ? self::hydrate($row) : null;
    }

    public function findById(int $id): ?OAuthClient
    {
        $row = $this->db->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_mintymcpserver_oauth_client` = ' . (int) $id
        );

        return is_array($row) && [] !== $row ? self::hydrate($row) : null;
    }

    public function touch(int $id): void
    {
        $client = new \MintyMcpServerOAuthClient($id);
        if (\Validate::isLoadedObject($client)) {
            $client->last_used_at = date('Y-m-d H:i:s');
            $client->update();
        }
    }

    /**
     * Forgets registrations never used for a connection (clients register again when needed).
     * Bulk housekeeping DELETE, like the audit log retention.
     */
    public function purgeUnused(int $olderThanHours): void
    {
        $this->db->execute(
            'DELETE c FROM `' . _DB_PREFIX_ . self::TABLE . '` c'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'mintymcpserver_token` t'
            . ' ON (t.`id_mintymcpserver_oauth_client` = c.`id_mintymcpserver_oauth_client`)'
            . ' WHERE t.`id_mintymcpserver_token` IS NULL'
            . ' AND c.`date_add` < DATE_SUB(NOW(), INTERVAL ' . max(1, $olderThanHours) . ' HOUR)'
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): OAuthClient
    {
        $uris = json_decode((string) $row['redirect_uris'], true);

        return new OAuthClient(
            (int) $row['id_mintymcpserver_oauth_client'],
            (string) $row['client_id'],
            isset($row['client_secret_hash']) && '' !== $row['client_secret_hash'] ? (string) $row['client_secret_hash'] : null,
            (string) $row['client_name'],
            is_array($uris) ? array_values(array_filter($uris, 'is_string')) : [],
            (string) $row['auth_method'],
            (int) $row['id_shop'],
        );
    }
}
