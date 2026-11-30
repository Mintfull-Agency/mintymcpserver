<?php

declare(strict_types=1);

/**
 * One MCP tool call (or refused connection) in the audit log. Also the rate-limit counter.
 *
 * Not namespaced on purpose: hooks are actionObjectMintyMcpServerLogAddAfter etc.
 */
class MintyMcpServerLog extends ObjectModel
{
    /** @var int|null */
    public $id_mintymcpserver_token;
    /** @var int|null */
    public $id_employee;
    /** @var int */
    public $id_shop;
    /** @var string */
    public $tool;
    /** @var string */
    public $status;
    /** @var string|null */
    public $message;
    /** @var string|null */
    public $arguments;
    /** @var int */
    public $duration_ms = 0;
    /** @var string|null */
    public $ip;
    /** @var string */
    public $date_add;

    /** @var array<string, mixed> */
    public static $definition = [
        'table' => 'mintymcpserver_log',
        'primary' => 'id_mintymcpserver_log',
        'fields' => [
            'id_mintymcpserver_token' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedInt', 'allow_null' => true],
            'id_employee' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedInt', 'allow_null' => true],
            'id_shop' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true],
            'tool' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 64],
            'status' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName', 'required' => true, 'size' => 16],
            // TYPE_HTML with isString: stored as sent (pSQL with htmlOK, no purifier). TYPE_STRING would
            // strip the tags, and the log would no longer show the <script> or onerror= an attempt carried.
            // The back office prints both escaped (Twig).
            'message' => ['type' => self::TYPE_HTML, 'validate' => 'isString', 'size' => 255, 'allow_null' => true],
            'arguments' => ['type' => self::TYPE_HTML, 'validate' => 'isString', 'allow_null' => true],
            'duration_ms' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedInt'],
            'ip' => ['type' => self::TYPE_STRING, 'validate' => 'isString', 'size' => 45, 'allow_null' => true],
            'date_add' => ['type' => self::TYPE_DATE, 'validate' => 'isDate'],
        ],
    ];
}
