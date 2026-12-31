<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Tables of PrestaShop itself, without the prefix: an extension tool can never declare them as its
 * own (ToolDefinition::$tables). Their rows belong to ObjectModels and core helpers that run hooks
 * and keep caches and related tables in step: an undo must go through them, never write the rows back.
 *
 * Union of the tables created by install-dev/data/db_structure.sql of PrestaShop 1.7.8.11, 8.0.5,
 * 8.1.7, 8.2.3, 9.0.0, 9.0.2, 9.1.0 and 9.2.0. The tables of this module are refused as well.
 */
final class CoreTables
{
    private const OWN_PREFIX = 'mintymcpserver';

    private const TABLES = [
        'access', 'accessory', 'address', 'address_format', 'admin_filter', 'alias', 'api_client',
        'attachment', 'attachment_lang', 'attribute', 'attribute_group', 'attribute_group_lang',
        'attribute_group_shop', 'attribute_impact', 'attribute_lang', 'attribute_shop', 'authorization_role',
        'b2b_role', 'b2b_role_authorization_role', 'business_entity', 'business_entity_address',
        'business_entity_customer_b2b', 'business_entity_identifier', 'business_identifier', 'carrier',
        'carrier_group', 'carrier_lang', 'carrier_shop', 'carrier_tax_rules_group_shop', 'carrier_zone',
        'cart', 'cart_cart_rule', 'cart_product', 'cart_rule', 'cart_rule_carrier', 'cart_rule_combination',
        'cart_rule_compatible_types', 'cart_rule_country', 'cart_rule_group', 'cart_rule_lang',
        'cart_rule_product_rule', 'cart_rule_product_rule_group', 'cart_rule_product_rule_value',
        'cart_rule_shop', 'cart_rule_type', 'cart_rule_type_lang', 'category', 'category_group',
        'category_lang', 'category_product', 'category_shop', 'cms', 'cms_category', 'cms_category_lang',
        'cms_category_shop', 'cms_lang', 'cms_role', 'cms_role_lang', 'cms_shop', 'configuration',
        'configuration_kpi', 'configuration_kpi_lang', 'configuration_lang', 'connections',
        'connections_page', 'connections_source', 'contact', 'contact_lang', 'contact_shop', 'country',
        'country_lang', 'country_shop', 'currency', 'currency_lang', 'currency_shop', 'customer',
        'customer_b2b', 'customer_group', 'customer_message', 'customer_message_sync_imap',
        'customer_session', 'customer_thread', 'customization', 'customization_field',
        'customization_field_lang', 'customized_data', 'date_range', 'delivery', 'employee',
        'employee_session', 'employee_shop', 'extra_property_definition', 'extra_property_definition_shop',
        'feature', 'feature_flag', 'feature_lang', 'feature_product', 'feature_shop', 'feature_value',
        'feature_value_lang', 'gender', 'gender_lang', 'group', 'group_lang', 'group_reduction',
        'group_shop', 'guest', 'hook', 'hook_alias', 'hook_module', 'hook_module_exceptions', 'image',
        'image_lang', 'image_shop', 'image_type', 'import_match', 'lang', 'lang_shop', 'log', 'mail',
        'manufacturer', 'manufacturer_lang', 'manufacturer_shop', 'memcached_servers', 'message',
        'message_readed', 'meta', 'meta_lang', 'module', 'module_access', 'module_carrier', 'module_country',
        'module_currency', 'module_group', 'module_history', 'module_preference', 'module_shop', 'mutation',
        'operating_system', 'order_carrier', 'order_cart_rule', 'order_detail', 'order_detail_tax',
        'order_history', 'order_invoice', 'order_invoice_payment', 'order_invoice_tax', 'order_message',
        'order_message_lang', 'order_payment', 'order_return', 'order_return_detail', 'order_return_state',
        'order_return_state_lang', 'order_slip', 'order_slip_detail', 'order_state', 'order_state_lang',
        'orders', 'pack', 'page', 'page_type', 'page_viewed', 'product', 'product_attachment',
        'product_attribute', 'product_attribute_combination', 'product_attribute_image',
        'product_attribute_lang', 'product_attribute_shop', 'product_carrier', 'product_country_tax',
        'product_download', 'product_group_reduction_cache', 'product_lang', 'product_sale', 'product_shop',
        'product_supplier', 'product_tag', 'profile', 'profile_lang', 'quick_access', 'quick_access_lang',
        'range_price', 'range_weight', 'referrer', 'referrer_cache', 'referrer_shop', 'request_sql',
        'required_field', 'risk', 'risk_lang', 'search_engine', 'search_index', 'search_word', 'shipment',
        'shipment_product', 'shop', 'shop_group', 'shop_url', 'smarty_cache', 'smarty_last_flush',
        'smarty_lazy_cache', 'specific_price', 'specific_price_priority', 'specific_price_rule',
        'specific_price_rule_condition', 'specific_price_rule_condition_group', 'state', 'stock',
        'stock_available', 'stock_mvt', 'stock_mvt_reason', 'stock_mvt_reason_lang', 'store', 'store_lang',
        'store_shop', 'supplier', 'supplier_lang', 'supplier_shop', 'supply_order', 'supply_order_detail',
        'supply_order_history', 'supply_order_receipt_history', 'supply_order_state',
        'supply_order_state_lang', 'tab', 'tab_lang', 'tab_module_preference', 'tag', 'tag_count', 'tax',
        'tax_lang', 'tax_rule', 'tax_rules_group', 'tax_rules_group_shop', 'timezone', 'translation',
        'warehouse', 'warehouse_carrier', 'warehouse_product_location', 'warehouse_shop', 'web_browser',
        'webservice_account', 'webservice_account_shop', 'webservice_permission', 'zone', 'zone_shop',
    ];

    public static function isCore(string $table): bool
    {
        $table = strtolower($table);

        return in_array($table, self::TABLES, true) || str_starts_with($table, self::OWN_PREFIX);
    }
}
