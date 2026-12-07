<?php

declare(strict_types=1);

/**
 * OAuth client registered dynamically (RFC 7591) by an MCP client (Claude, ChatGPT, Codex...).
 * The client secret, when there is one, is stored as a SHA-256 hash only.
 *
 * Not namespaced on purpose: hooks are actionObjectMintyMcpServerOAuthClientAddAfter, etc.
 */
class MintyMcpServerOAuthClient extends ObjectModel
{
    /** @var string */
    public $client_id;
    /** @var string|null */
    public $client_secret_hash;
    /** @var string */
    public $client_name;
    /** @var string JSON list of redirect URIs */
    public $redirect_uris;
    /** @var string none, client_secret_post or client_secret_basic */
    public $auth_method;
    /** @var int shop whose endpoint received the registration */
    public $id_shop;
    /** @var string|null */
    public $registration_ip;
    /** @var string|null */
    public $last_used_at;
    /** @var string */
    public $date_add;

    /** @var array<string, mixed> */
    public static $definition = [
        'table' => 'mintymcpserver_oauth_client',
        'primary' => 'id_mintymcpserver_oauth_client',
        'fields' => [
            'client_id' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 64],
            'client_secret_hash' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'size' => 64, 'allow_null' => true],
            'client_name' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 64],
            'redirect_uris' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'required' => true],
            'auth_method' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 32],
            'id_shop' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'registration_ip' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'size' => 45, 'allow_null' => true],
            'last_used_at' => ['type' => self::TYPE_DATE, 'validate' => 'isDate', 'allow_null' => true],
            'date_add' => ['type' => self::TYPE_DATE, 'validate' => 'isDate'],
        ],
    ];
}
