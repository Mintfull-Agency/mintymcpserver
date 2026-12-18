<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

return [
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_token` (
        `id_mintymcpserver_token` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_employee` INT UNSIGNED NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `name` VARCHAR(64) NOT NULL,
        `token_prefix` VARCHAR(16) NOT NULL,
        `token_hash` CHAR(64) NOT NULL,
        `scopes` TEXT NOT NULL,
        `allowed_ips` VARCHAR(255) NULL DEFAULT NULL,
        `expires_at` DATETIME NULL DEFAULT NULL,
        `last_used_at` DATETIME NULL DEFAULT NULL,
        `last_used_ip` VARCHAR(45) NULL DEFAULT NULL,
        `revoked_at` DATETIME NULL DEFAULT NULL,
        `id_employee_revoker` INT UNSIGNED NULL DEFAULT NULL,
        `source` VARCHAR(16) NOT NULL DEFAULT \'manual\',
        `id_mintymcpserver_oauth_client` INT UNSIGNED NULL DEFAULT NULL,
        `access_expires_at` DATETIME NULL DEFAULT NULL,
        `refresh_hash` CHAR(64) NULL DEFAULT NULL,
        `previous_refresh_hash` CHAR(64) NULL DEFAULT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_mintymcpserver_token`),
        UNIQUE KEY `token_hash` (`token_hash`),
        UNIQUE KEY `refresh_hash` (`refresh_hash`),
        KEY `previous_refresh_hash` (`previous_refresh_hash`),
        KEY `employee_shop` (`id_employee`, `id_shop`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_oauth_client` (
        `id_mintymcpserver_oauth_client` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `client_id` VARCHAR(64) NOT NULL,
        `client_secret_hash` CHAR(64) NULL DEFAULT NULL,
        `client_name` VARCHAR(64) NOT NULL,
        `redirect_uris` TEXT NOT NULL,
        `auth_method` VARCHAR(32) NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `registration_ip` VARCHAR(45) NULL DEFAULT NULL,
        `last_used_at` DATETIME NULL DEFAULT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_mintymcpserver_oauth_client`),
        UNIQUE KEY `client_id` (`client_id`),
        KEY `date_add` (`date_add`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_oauth_code` (
        `id_mintymcpserver_oauth_code` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `code_hash` CHAR(64) NOT NULL,
        `id_mintymcpserver_oauth_client` INT UNSIGNED NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `scopes` TEXT NOT NULL,
        `redirect_uri` TEXT NOT NULL,
        `code_challenge` VARCHAR(128) NOT NULL,
        `resource` VARCHAR(255) NULL DEFAULT NULL,
        `expires_at` DATETIME NOT NULL,
        `used_at` DATETIME NULL DEFAULT NULL,
        `id_mintymcpserver_token` INT UNSIGNED NULL DEFAULT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_mintymcpserver_oauth_code`),
        UNIQUE KEY `code_hash` (`code_hash`),
        KEY `expires_at` (`expires_at`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_log` (
        `id_mintymcpserver_log` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_mintymcpserver_token` INT UNSIGNED NULL DEFAULT NULL,
        `id_employee` INT UNSIGNED NULL DEFAULT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `tool` VARCHAR(64) NOT NULL,
        `status` VARCHAR(16) NOT NULL,
        `message` VARCHAR(255) NULL DEFAULT NULL,
        `arguments` TEXT NULL,
        `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
        `ip` VARCHAR(45) NULL DEFAULT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_mintymcpserver_log`),
        KEY `token_date` (`id_mintymcpserver_token`, `date_add`),
        KEY `shop_employee` (`id_shop`, `id_employee`),
        KEY `date_add` (`date_add`),
        KEY `tool_ip_date` (`tool`, `ip`, `date_add`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_dropped_image` (
        `id_dropped_image` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `file` VARCHAR(64) NOT NULL,
        `original_name` VARCHAR(255) NOT NULL DEFAULT \'\',
        `width` INT UNSIGNED NOT NULL DEFAULT 0,
        `height` INT UNSIGNED NOT NULL DEFAULT 0,
        `bytes` INT UNSIGNED NOT NULL DEFAULT 0,
        `fingerprint` VARCHAR(152) NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL DEFAULT 0,
        `id_shop` INT UNSIGNED NOT NULL DEFAULT 0,
        `attachments` TEXT NULL,
        `date_add` DATETIME NOT NULL,
        `date_attached` DATETIME NULL,
        PRIMARY KEY (`id_dropped_image`),
        KEY `pending` (`date_attached`, `date_add`),
        KEY `shop_pending` (`id_shop`, `date_attached`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_image_fingerprint` (
        `id_image` INT UNSIGNED NOT NULL,
        `fingerprint` VARCHAR(152) NOT NULL,
        `file_mtime` INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (`id_image`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_block_revision` (
        `id_revision` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_prettyblocks` INT UNSIGNED NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `config` LONGTEXT NULL,
        `state` LONGTEXT NULL,
        `code` VARCHAR(255) NOT NULL DEFAULT \'\',
        `name` VARCHAR(255) NOT NULL DEFAULT \'\',
        `zone_name` VARCHAR(255) NOT NULL DEFAULT \'\',
        `id_lang` INT UNSIGNED NOT NULL DEFAULT 0,
        `template` LONGTEXT NULL,
        `default_params` LONGTEXT NULL,
        `tool` VARCHAR(64) NOT NULL DEFAULT \'\',
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_revision`),
        KEY `block` (`id_shop`, `id_prettyblocks`, `id_revision`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_login_code` (
        `id_mintymcpserver_login_code` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `challenge_hash` CHAR(64) NOT NULL,
        `code_hash` CHAR(64) NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
        `sends` TINYINT UNSIGNED NOT NULL DEFAULT 1,
        `expires_at` DATETIME NOT NULL,
        `last_sent_at` DATETIME NOT NULL,
        `verified_at` DATETIME NULL DEFAULT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_mintymcpserver_login_code`),
        UNIQUE KEY `challenge_hash` (`challenge_hash`),
        KEY `employee_sent` (`id_employee`, `last_sent_at`),
        KEY `expires_at` (`expires_at`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    // History of the changes made through the MCP server (History\ChangeStore): what a tool call
    // changed, object by object, kept short (last versions of each object, 30 days).
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_change_set` (
        `id_change_set` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_shop` INT UNSIGNED NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL,
        `id_mintymcpserver_token` INT UNSIGNED NULL DEFAULT NULL,
        `id_mintymcpserver_log` INT UNSIGNED NULL DEFAULT NULL,
        `tool` VARCHAR(64) NOT NULL,
        `status` VARCHAR(16) NOT NULL,
        `note` VARCHAR(32) NULL DEFAULT NULL,
        `object_count` INT UNSIGNED NOT NULL DEFAULT 0,
        `reverts_change_set` INT UNSIGNED NULL DEFAULT NULL,
        `reverted_by_change_set` INT UNSIGNED NULL DEFAULT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_change_set`),
        KEY `shop_employee` (`id_shop`, `id_employee`, `id_change_set`),
        KEY `date_add` (`date_add`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_change` (
        `id_change` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_change_set` INT UNSIGNED NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `operation` VARCHAR(16) NOT NULL,
        `object_type` VARCHAR(128) NOT NULL,
        `object_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `object_ref` VARCHAR(191) NOT NULL,
        `owner_ref` VARCHAR(64) NOT NULL DEFAULT \'\',
        `former_owner_ref` VARCHAR(64) NOT NULL DEFAULT \'\',
        `label` VARCHAR(255) NOT NULL DEFAULT \'\',
        `payload` MEDIUMTEXT NOT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_change`),
        KEY `change_set` (`id_change_set`, `id_change`),
        KEY `object` (`id_shop`, `object_ref`, `id_change`),
        KEY `owner` (`owner_ref`),
        KEY `former_owner` (`former_owner_ref`),
        KEY `date_add` (`date_add`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    // Idempotency keys of order_create (Order\OrderIdempotencyRepository): the order a key created,
    // so that a retried call does not create a duplicate. Kept 30 days.
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_order_idempotency` (
        `id_shop` INT UNSIGNED NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL,
        `key_hash` CHAR(64) NOT NULL,
        `request_hash` CHAR(64) NOT NULL,
        `token` CHAR(32) NOT NULL,
        `id_cart` INT UNSIGNED NOT NULL DEFAULT 0,
        `id_order` INT UNSIGNED NOT NULL DEFAULT 0,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_shop`, `id_employee`, `key_hash`),
        KEY `date_add` (`date_add`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    // Confirmation tokens of the dry runs (Mcp\Confirmation\WriteConfirmationRepository): the hash of
    // each token, the hash of the arguments it confirms and its connection. Valid 10 minutes, single use.
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_write_confirmation` (
        `id_write_confirmation` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `token_hash` CHAR(64) NOT NULL,
        `tool` VARCHAR(64) NOT NULL,
        `arguments_hash` CHAR(64) NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL,
        `id_mintymcpserver_token` INT UNSIGNED NOT NULL,
        `used` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
        `used_at` DATETIME NULL DEFAULT NULL,
        `expires_at` DATETIME NOT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_write_confirmation`),
        UNIQUE KEY `token_hash` (`token_hash`),
        KEY `expires_at` (`expires_at`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    // E-mails sent to customers by customer_message_send (CustomerMessage\CustomerMessageRepository):
    // the daily cap of the shop and the delay before writing to the same customer again. No address
    // nor message text: the subject only. Test e-mails to the employee are kept with is_test = 1.
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_customer_message` (
        `id_customer_message` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `id_shop` INT UNSIGNED NOT NULL,
        `id_customer` INT UNSIGNED NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL,
        `id_mintymcpserver_token` INT UNSIGNED NULL DEFAULT NULL,
        `type` VARCHAR(32) NOT NULL,
        `id_cart_rule` INT UNSIGNED NOT NULL DEFAULT 0,
        `subject` VARCHAR(255) NOT NULL DEFAULT \'\',
        `is_test` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
        `sent` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_customer_message`),
        KEY `shop_date` (`id_shop`, `date_add`),
        KEY `customer_date` (`id_customer`, `date_add`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    // Customers who asked, from the link of such an e-mail, not to get them any more.
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_customer_message_optout` (
        `id_customer` INT UNSIGNED NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_customer`, `id_shop`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',

    // Drafts of pb_preview (PrettyBlocks\PreviewStore): a PrettyBlocks zone as it would be after a
    // change, rendered by the "preview" front controller. Only the hash of the link key is stored. Kept 1 hour.
    'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_pb_preview` (
        `id_pb_preview` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `key_hash` CHAR(64) NOT NULL,
        `id_shop` INT UNSIGNED NOT NULL,
        `id_lang` INT UNSIGNED NOT NULL,
        `id_employee` INT UNSIGNED NOT NULL,
        `id_mintymcpserver_token` INT UNSIGNED NOT NULL,
        `zone_name` VARCHAR(255) NOT NULL,
        `blocks` LONGTEXT NOT NULL,
        `expires_at` DATETIME NOT NULL,
        `date_add` DATETIME NOT NULL,
        PRIMARY KEY (`id_pb_preview`),
        UNIQUE KEY `key_hash` (`key_hash`),
        KEY `token` (`id_mintymcpserver_token`),
        KEY `expires_at` (`expires_at`)
    ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
];
