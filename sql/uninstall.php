<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

return [
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_log`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_token`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_oauth_code`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_oauth_client`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_dropped_image`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_image_fingerprint`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_block_revision`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_login_code`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_change`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_change_set`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_order_idempotency`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_write_confirmation`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_customer_message`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_customer_message_optout`',
    'DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'mintymcpserver_pb_preview`',
];
