<?php

declare(strict_types=1);

/**
 * MCP access token (secret stored as a SHA-256 hash only).
 *
 * Not namespaced on purpose: ObjectModel derives hook names from the class name, so other modules
 * can listen to actionObjectMintyMcpServerTokenAddAfter / UpdateAfter / DeleteAfter.
 */
class MintyMcpServerToken extends ObjectModel
{
    /** @var int */
    public $id_employee;
    /** @var int */
    public $id_shop;
    /** @var string */
    public $name;
    /** @var string */
    public $token_prefix;
    /** @var string */
    public $token_hash;
    /** @var string JSON list of capability values */
    public $scopes;
    /** @var string|null comma separated IPs or CIDR ranges */
    public $allowed_ips;
    /** @var string|null */
    public $expires_at;
    /** @var string|null */
    public $last_used_at;
    /** @var string|null */
    public $last_used_ip;
    /** @var string|null */
    public $revoked_at;
    /** @var int|null */
    public $id_employee_revoker;
    /** @var string "manual" (created in the back office) or "oauth" (connection approved by the employee) */
    public $source = 'manual';
    /** @var int|null */
    public $id_mintymcpserver_oauth_client;
    /** @var string|null end of the current OAuth access token (expires_at is the end of the connection) */
    public $access_expires_at;
    /** @var string|null SHA-256 of the current OAuth refresh token */
    public $refresh_hash;
    /** @var string|null SHA-256 of the refresh token it replaced, kept to detect a replayed refresh token */
    public $previous_refresh_hash;
    /** @var string */
    public $date_add;

    /** @var array<string, mixed> */
    public static $definition = [
        'table' => 'mintymcpserver_token',
        'primary' => 'id_mintymcpserver_token',
        'fields' => [
            'id_employee' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'id_shop' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'name' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 64],
            'token_prefix' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 16],
            'token_hash' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'required' => true, 'size' => 64],
            'scopes' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'required' => true],
            'allowed_ips' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'size' => 255, 'allow_null' => true],
            'expires_at' => ['type' => self::TYPE_DATE, 'validate' => 'isDate', 'allow_null' => true],
            'last_used_at' => ['type' => self::TYPE_DATE, 'validate' => 'isDate', 'allow_null' => true],
            'last_used_ip' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'size' => 45, 'allow_null' => true],
            'revoked_at' => ['type' => self::TYPE_DATE, 'validate' => 'isDate', 'allow_null' => true],
            'id_employee_revoker' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedInt', 'allow_null' => true],
            'source' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 16],
            'id_mintymcpserver_oauth_client' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedInt', 'allow_null' => true],
            'access_expires_at' => ['type' => self::TYPE_DATE, 'validate' => 'isDate', 'allow_null' => true],
            'refresh_hash' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'size' => 64, 'allow_null' => true],
            'previous_refresh_hash' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'size' => 64, 'allow_null' => true],
            'date_add' => ['type' => self::TYPE_DATE, 'validate' => 'isDate'],
        ],
    ];
}
