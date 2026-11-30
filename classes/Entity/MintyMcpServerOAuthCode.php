<?php

declare(strict_types=1);

/**
 * Single-use OAuth authorization code (stored as a SHA-256 hash only), bound to the client,
 * the employee who approved it, the redirect URI and the PKCE challenge.
 *
 * Not namespaced on purpose: hooks are actionObjectMintyMcpServerOAuthCodeAddAfter, etc.
 */
class MintyMcpServerOAuthCode extends ObjectModel
{
    /** @var string */
    public $code_hash;
    /** @var int */
    public $id_mintymcpserver_oauth_client;
    /** @var int */
    public $id_employee;
    /** @var int */
    public $id_shop;
    /** @var string JSON list of capability values */
    public $scopes;
    /** @var string */
    public $redirect_uri;
    /** @var string */
    public $code_challenge;
    /** @var string|null */
    public $resource;
    /** @var string */
    public $expires_at;
    /** @var string|null */
    public $used_at;
    /** @var int|null connection created from this code, revoked if the code is replayed */
    public $id_mintymcpserver_token;
    /** @var string */
    public $date_add;

    /** @var array<string, mixed> */
    public static $definition = [
        'table' => 'mintymcpserver_oauth_code',
        'primary' => 'id_mintymcpserver_oauth_code',
        'fields' => [
            'code_hash' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'required' => true, 'size' => 64],
            'id_mintymcpserver_oauth_client' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'id_employee' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'id_shop' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'scopes' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'required' => true],
            'redirect_uri' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'required' => true],
            'code_challenge' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'required' => true, 'size' => 128],
            'resource' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'size' => 255, 'allow_null' => true],
            'expires_at' => ['type' => self::TYPE_DATE, 'validate' => 'isDate', 'required' => true],
            'used_at' => ['type' => self::TYPE_DATE, 'validate' => 'isDate', 'allow_null' => true],
            'id_mintymcpserver_token' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedInt', 'allow_null' => true],
            'date_add' => ['type' => self::TYPE_DATE, 'validate' => 'isDate'],
        ],
    ];
}
