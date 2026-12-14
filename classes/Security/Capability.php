<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

/**
 * The built-in rights a token can carry. Other modules add their own through RightCatalog.
 *
 * Each capability maps to one PrestaShop back-office tab and one CRUD permission:
 * the employee who owns the token must hold that permission in their profile
 * (Advanced Parameters > Permissions), checked again on every call.
 *
 * @api
 */
enum Capability: string implements RightInterface
{
    case PRODUCTS_READ = 'products.read';
    case PRODUCTS_CREATE = 'products.create';
    case PRODUCTS_UPDATE = 'products.update';
    case PRODUCTS_DELETE = 'products.delete';
    case CATEGORIES_CREATE = 'categories.create';
    case CATEGORIES_UPDATE = 'categories.update';
    case CATEGORIES_DELETE = 'categories.delete';
    case FEATURES_CREATE = 'features.create';
    case CUSTOMERS_READ = 'customers.read';
    case CUSTOMERS_CREATE = 'customers.create';
    case CUSTOMERS_UPDATE = 'customers.update';
    case CUSTOMERS_DELETE = 'customers.delete';
    case PERSONAL_DATA_READ = 'personal_data.read';
    case ADDRESSES_READ = 'addresses.read';
    case ADDRESSES_CREATE = 'addresses.create';
    case ADDRESSES_UPDATE = 'addresses.update';
    case ADDRESSES_DELETE = 'addresses.delete';
    case CART_RULES_READ = 'cart_rules.read';
    case CART_RULES_CREATE = 'cart_rules.create';
    case CART_RULES_UPDATE = 'cart_rules.update';
    case CART_RULES_DELETE = 'cart_rules.delete';
    case ORDERS_READ = 'orders.read';
    case ORDERS_CREATE = 'orders.create';
    case ORDERS_UPDATE = 'orders.update';
    case ORDERS_DELETE = 'orders.delete';
    case STATS_READ = 'stats.read';
    case CMS_READ = 'cms.read';
    case CMS_CREATE = 'cms.create';
    case CMS_UPDATE = 'cms.update';
    case CMS_DELETE = 'cms.delete';
    case CONTENT_READ = 'content.read';
    case CONTENT_UPDATE = 'content.update';
    case TRANSLATIONS_UPDATE = 'translations.update';
    case FEATURES_UPDATE = 'features.update';
    case FEATURES_DELETE = 'features.delete';
    case ATTRIBUTES_READ = 'attributes.read';
    case ATTRIBUTES_CREATE = 'attributes.create';
    case ATTRIBUTES_UPDATE = 'attributes.update';
    case ATTRIBUTES_DELETE = 'attributes.delete';
    case BRANDS_READ = 'brands.read';
    case BRANDS_CREATE = 'brands.create';
    case BRANDS_UPDATE = 'brands.update';
    case BRANDS_DELETE = 'brands.delete';
    case SUPPLIERS_READ = 'suppliers.read';
    case SUPPLIERS_CREATE = 'suppliers.create';
    case SUPPLIERS_UPDATE = 'suppliers.update';
    case SUPPLIERS_DELETE = 'suppliers.delete';
    case TAX_RULES_READ = 'tax_rules.read';
    case TAX_RULES_CREATE = 'tax_rules.create';
    case ATTACHMENTS_READ = 'attachments.read';
    case STOCK_READ = 'stock.read';
    case STOCK_UPDATE = 'stock.update';
    case PRICE_RULES_READ = 'price_rules.read';
    case PRICE_RULES_CREATE = 'price_rules.create';
    case PRICE_RULES_UPDATE = 'price_rules.update';
    case PRICE_RULES_DELETE = 'price_rules.delete';
    case CUSTOMER_GROUPS_READ = 'customer_groups.read';
    case ORDERS_REFUND = 'orders.refund';
    case ORDER_STATUSES_READ = 'order_statuses.read';
    case ORDER_STATUSES_CREATE = 'order_statuses.create';
    case ORDER_STATUSES_UPDATE = 'order_statuses.update';
    case ORDER_STATUSES_DELETE = 'order_statuses.delete';
    case CARRIERS_READ = 'carriers.read';
    case CARTS_READ = 'carts.read';
    case SEO_READ = 'seo.read';
    case SEO_UPDATE = 'seo.update';
    case MODULES_READ = 'modules.read';
    case MODULES_UPDATE = 'modules.update';
    case MENU_READ = 'menu.read';
    case MENU_UPDATE = 'menu.update';
    case THEME_READ = 'theme.read';
    case THEME_UPDATE = 'theme.update';
    case CACHE_READ = 'cache.read';
    case CACHE_CLEAR = 'cache.clear';
    case CUSTOMER_SERVICE_READ = 'customer_service.read';
    case CUSTOMER_SERVICE_UPDATE = 'customer_service.update';
    case CUSTOMER_SERVICE_REPLY = 'customer_service.reply';
    case MERCHANDISE_RETURNS_READ = 'merchandise_returns.read';
    case MERCHANDISE_RETURNS_UPDATE = 'merchandise_returns.update';
    case MERCHANDISE_RETURNS_DELETE = 'merchandise_returns.delete';
    // ---- Carriers and shipping ----
    case CARRIERS_UPDATE = 'carriers.update';
    case SHIPPING_UPDATE = 'shipping.update';
    // ---- Product reviews (productcomments module) ----
    case PRODUCT_COMMENTS_READ = 'product_comments.read';
    case PRODUCT_COMMENTS_MODERATE = 'product_comments.moderate';
    // ---- Messages to customers ----
    case CUSTOMER_MESSAGES_SEND = 'customer_messages.send';

    public function id(): string
    {
        return $this->value;
    }

    public function module(): ?string
    {
        return null;
    }

    public function isSensitive(): bool
    {
        return $this->isWrite() || self::PERSONAL_DATA_READ === $this;
    }

    public function tabClassName(): string
    {
        return match ($this) {
            self::PRODUCTS_READ, self::PRODUCTS_CREATE, self::PRODUCTS_UPDATE, self::PRODUCTS_DELETE => 'AdminProducts',
            self::CATEGORIES_CREATE, self::CATEGORIES_UPDATE, self::CATEGORIES_DELETE => 'AdminCategories',
            self::FEATURES_CREATE => 'AdminFeatures',
            self::CUSTOMERS_READ, self::CUSTOMERS_CREATE, self::CUSTOMERS_UPDATE, self::CUSTOMERS_DELETE, self::PERSONAL_DATA_READ => 'AdminCustomers',
            self::ADDRESSES_READ, self::ADDRESSES_CREATE, self::ADDRESSES_UPDATE, self::ADDRESSES_DELETE => 'AdminAddresses',
            self::CART_RULES_READ, self::CART_RULES_CREATE, self::CART_RULES_UPDATE, self::CART_RULES_DELETE => 'AdminCartRules',
            self::ORDERS_READ, self::ORDERS_CREATE, self::ORDERS_UPDATE, self::ORDERS_DELETE => 'AdminOrders',
            self::STATS_READ => 'AdminStats',
            self::CMS_READ, self::CMS_CREATE, self::CMS_UPDATE, self::CMS_DELETE => 'AdminCmsContent',
            // PrettyBlocks: its "Theme & Logo > PrettyBlocks" page.
            self::CONTENT_READ, self::CONTENT_UPDATE => 'AdminThemeManagerController',
            // Translation guidelines: the right to change the shop translations.
            self::TRANSLATIONS_UPDATE => 'AdminTranslations',
            self::FEATURES_UPDATE, self::FEATURES_DELETE => 'AdminFeatures',
            self::ATTRIBUTES_READ, self::ATTRIBUTES_CREATE, self::ATTRIBUTES_UPDATE, self::ATTRIBUTES_DELETE => 'AdminAttributesGroups',
            self::BRANDS_READ, self::BRANDS_CREATE, self::BRANDS_UPDATE, self::BRANDS_DELETE => 'AdminManufacturers',
            self::SUPPLIERS_READ, self::SUPPLIERS_CREATE, self::SUPPLIERS_UPDATE, self::SUPPLIERS_DELETE => 'AdminSuppliers',
            self::TAX_RULES_READ, self::TAX_RULES_CREATE => 'AdminTaxRulesGroup',
            self::ATTACHMENTS_READ => 'AdminAttachments',
            self::STOCK_READ, self::STOCK_UPDATE => 'AdminStockManagement',
            self::PRICE_RULES_READ, self::PRICE_RULES_CREATE, self::PRICE_RULES_UPDATE, self::PRICE_RULES_DELETE => 'AdminSpecificPriceRule',
            self::CUSTOMER_GROUPS_READ => 'AdminGroups',
            self::ORDERS_REFUND => 'AdminOrders',
            self::ORDER_STATUSES_READ, self::ORDER_STATUSES_CREATE, self::ORDER_STATUSES_UPDATE, self::ORDER_STATUSES_DELETE => 'AdminStatuses',
            self::CARRIERS_READ => 'AdminCarriers',
            self::CARTS_READ => 'AdminCarts',
            self::SEO_READ, self::SEO_UPDATE => 'AdminMeta',
            self::MODULES_READ, self::MODULES_UPDATE, self::MENU_READ, self::MENU_UPDATE => 'AdminModulesSf',
            self::THEME_READ, self::THEME_UPDATE => 'AdminThemes',
            self::CACHE_READ, self::CACHE_CLEAR => 'AdminPerformance',
            // Customers > Customer Service.
            self::CUSTOMER_SERVICE_READ, self::CUSTOMER_SERVICE_UPDATE, self::CUSTOMER_SERVICE_REPLY => 'AdminCustomerThreads',
            // Customer Service > Merchandise Returns (legacy AdminReturn page, Symfony page from 9.x: same tab).
            self::MERCHANDISE_RETURNS_READ, self::MERCHANDISE_RETURNS_UPDATE, self::MERCHANDISE_RETURNS_DELETE => 'AdminReturn',
            self::CARRIERS_UPDATE => 'AdminCarriers',
            self::SHIPPING_UPDATE => 'AdminShipping',
            // productcomments has no tab: its reviews are moderated on its configuration page (Modules >
            // Module Manager > Configure), guarded by the module permissions of the profile (psRole()).
            self::PRODUCT_COMMENTS_READ, self::PRODUCT_COMMENTS_MODERATE => 'AdminModules',
            // Writing to a customer is what Customers > Customer Service does.
            self::CUSTOMER_MESSAGES_SEND => 'AdminCustomerThreads',
        };
    }

    /**
     * @return 'read'|'create'|'update'|'delete'
     */
    public function permission(): string
    {
        // customer_service.reply: replying adds a message, which the back office allows with "add" and "edit"
        // (the reply tool also requires customer_service.update for the second one).
        return match ($this) {
            self::PRODUCTS_CREATE, self::CATEGORIES_CREATE, self::CUSTOMERS_CREATE, self::ADDRESSES_CREATE,
            self::CART_RULES_CREATE, self::ORDERS_CREATE, self::CMS_CREATE, self::FEATURES_CREATE,
            self::ATTRIBUTES_CREATE, self::BRANDS_CREATE, self::SUPPLIERS_CREATE, self::TAX_RULES_CREATE, self::PRICE_RULES_CREATE, self::ORDER_STATUSES_CREATE, self::CUSTOMER_SERVICE_REPLY, self::CUSTOMER_MESSAGES_SEND => 'create',
            self::PRODUCTS_UPDATE, self::CATEGORIES_UPDATE, self::CUSTOMERS_UPDATE, self::ADDRESSES_UPDATE,
            self::CART_RULES_UPDATE, self::ORDERS_UPDATE, self::CMS_UPDATE, self::CONTENT_UPDATE, self::TRANSLATIONS_UPDATE,
            self::FEATURES_UPDATE, self::ATTRIBUTES_UPDATE, self::BRANDS_UPDATE, self::SUPPLIERS_UPDATE, self::STOCK_UPDATE, self::PRICE_RULES_UPDATE, self::ORDERS_REFUND, self::ORDER_STATUSES_UPDATE, self::SEO_UPDATE, self::MODULES_UPDATE, self::MENU_UPDATE, self::THEME_UPDATE, self::CUSTOMER_SERVICE_UPDATE, self::MERCHANDISE_RETURNS_UPDATE,
            self::CARRIERS_UPDATE, self::SHIPPING_UPDATE, self::PRODUCT_COMMENTS_MODERATE => 'update',
            self::PRODUCTS_DELETE, self::CATEGORIES_DELETE, self::CUSTOMERS_DELETE, self::ADDRESSES_DELETE,
            self::CART_RULES_DELETE, self::ORDERS_DELETE, self::CMS_DELETE,
            self::FEATURES_DELETE, self::ATTRIBUTES_DELETE, self::BRANDS_DELETE, self::SUPPLIERS_DELETE, self::PRICE_RULES_DELETE, self::ORDER_STATUSES_DELETE, self::CACHE_CLEAR, self::MERCHANDISE_RETURNS_DELETE => 'delete',
            default => 'read',
        };
    }

    /**
     * PrestaShop authorization role slug, as stored in ps_authorization_role.
     */
    public function psRole(): string
    {
        $module = $this->permissionModule();
        if (null !== $module) {
            // Module permissions of Advanced Parameters > Team > Permissions: view is READ, configure is UPDATE.
            return sprintf('ROLE_MOD_MODULE_%s_%s', strtoupper($module), strtoupper($this->permission()));
        }

        return sprintf('ROLE_MOD_TAB_%s_%s', strtoupper($this->tabClassName()), strtoupper($this->permission()));
    }

    /**
     * Module whose own permissions (view, configure) the employee profile must hold, instead of a tab
     * permission: for content managed on a module's configuration page, which has no tab of its own.
     */
    public function permissionModule(): ?string
    {
        return match ($this) {
            self::PRODUCT_COMMENTS_READ, self::PRODUCT_COMMENTS_MODERATE => 'productcomments',
            default => null,
        };
    }

    /**
     * Name of the permission in the back office: "view" and "configure" for a module permission.
     */
    public function permissionLabel(): string
    {
        if (null === $this->permissionModule()) {
            return $this->permission();
        }

        return 'read' === $this->permission() ? 'view' : 'configure';
    }

    public function isWrite(): bool
    {
        return 'read' !== $this->permission();
    }

    public function group(): string
    {
        return match ($this) {
            self::PRODUCTS_READ, self::PRODUCTS_CREATE, self::PRODUCTS_UPDATE, self::PRODUCTS_DELETE,
            self::CATEGORIES_CREATE, self::CATEGORIES_UPDATE, self::CATEGORIES_DELETE, self::FEATURES_CREATE => 'products',
            self::CUSTOMERS_READ, self::CUSTOMERS_CREATE, self::CUSTOMERS_UPDATE, self::CUSTOMERS_DELETE, self::PERSONAL_DATA_READ,
            self::ADDRESSES_READ, self::ADDRESSES_CREATE, self::ADDRESSES_UPDATE, self::ADDRESSES_DELETE => 'customers',
            self::CART_RULES_READ, self::CART_RULES_CREATE, self::CART_RULES_UPDATE, self::CART_RULES_DELETE => 'cart_rules',
            self::ORDERS_READ, self::ORDERS_CREATE, self::ORDERS_UPDATE, self::ORDERS_DELETE => 'orders',
            self::STATS_READ => 'stats',
            self::CMS_READ, self::CMS_CREATE, self::CMS_UPDATE, self::CMS_DELETE,
            self::CONTENT_READ, self::CONTENT_UPDATE, self::TRANSLATIONS_UPDATE => 'content',
            self::FEATURES_UPDATE, self::FEATURES_DELETE, self::ATTRIBUTES_READ, self::ATTRIBUTES_CREATE, self::ATTRIBUTES_UPDATE, self::ATTRIBUTES_DELETE, self::BRANDS_READ, self::BRANDS_CREATE, self::BRANDS_UPDATE, self::BRANDS_DELETE, self::SUPPLIERS_READ, self::SUPPLIERS_CREATE, self::SUPPLIERS_UPDATE, self::SUPPLIERS_DELETE, self::TAX_RULES_READ, self::TAX_RULES_CREATE, self::ATTACHMENTS_READ => 'products',
            self::STOCK_READ, self::STOCK_UPDATE => 'stock',
            self::PRICE_RULES_READ, self::PRICE_RULES_CREATE, self::PRICE_RULES_UPDATE, self::PRICE_RULES_DELETE => 'cart_rules',
            self::CUSTOMER_GROUPS_READ => 'customers',
            self::ORDERS_REFUND, self::ORDER_STATUSES_READ, self::ORDER_STATUSES_CREATE, self::ORDER_STATUSES_UPDATE, self::ORDER_STATUSES_DELETE, self::CARRIERS_READ, self::CARTS_READ,
            self::MERCHANDISE_RETURNS_READ, self::MERCHANDISE_RETURNS_UPDATE, self::MERCHANDISE_RETURNS_DELETE => 'orders',
            self::SEO_READ, self::SEO_UPDATE => 'seo',
            self::MODULES_READ, self::MODULES_UPDATE, self::MENU_READ, self::MENU_UPDATE, self::THEME_READ, self::THEME_UPDATE, self::CACHE_READ, self::CACHE_CLEAR => 'shop',
            self::CUSTOMER_SERVICE_READ, self::CUSTOMER_SERVICE_UPDATE, self::CUSTOMER_SERVICE_REPLY, self::CUSTOMER_MESSAGES_SEND => 'customer_service',
            self::CARRIERS_UPDATE, self::SHIPPING_UPDATE => 'orders',
            self::PRODUCT_COMMENTS_READ, self::PRODUCT_COMMENTS_MODERATE => 'products',
        };
    }

    /**
     * English label, translated in the back office through the Modules.Mintymcpserver.Admin domain.
     */
    public function label(): string
    {
        return match ($this) {
            self::PRODUCTS_READ => 'Read products and catalog',
            self::PRODUCTS_CREATE => 'Create products',
            self::PRODUCTS_UPDATE => 'Update products',
            self::PRODUCTS_DELETE => 'Delete products',
            self::CATEGORIES_CREATE => 'Create categories',
            self::CATEGORIES_UPDATE => 'Update categories',
            self::CATEGORIES_DELETE => 'Delete categories',
            self::FEATURES_CREATE => 'Create product features and values',
            self::CUSTOMERS_READ => 'Read customers (personal data masked)',
            self::CUSTOMERS_CREATE => 'Create customers',
            self::CUSTOMERS_UPDATE => 'Update customers',
            self::CUSTOMERS_DELETE => 'Delete customers',
            self::PERSONAL_DATA_READ => 'Unmask personal data (emails, addresses, phones)',
            self::ADDRESSES_READ => 'Read customer addresses',
            self::ADDRESSES_CREATE => 'Create customer addresses',
            self::ADDRESSES_UPDATE => 'Update customer addresses',
            self::ADDRESSES_DELETE => 'Delete customer addresses',
            self::CART_RULES_READ => 'Read cart rules',
            self::CART_RULES_CREATE => 'Create cart rules',
            self::CART_RULES_UPDATE => 'Update cart rules',
            self::CART_RULES_DELETE => 'Delete cart rules',
            self::ORDERS_READ => 'Read orders',
            self::ORDERS_CREATE => 'Create orders',
            self::ORDERS_UPDATE => 'Update orders (status, tracking, notes, messages)',
            self::ORDERS_DELETE => 'Cancel orders',
            self::STATS_READ => 'Read statistics',
            self::CMS_READ => 'Read CMS pages',
            self::CMS_CREATE => 'Create CMS pages and categories',
            self::CMS_UPDATE => 'Update CMS pages and categories',
            self::CMS_DELETE => 'Delete CMS pages and categories',
            self::CONTENT_READ => 'Read PrettyBlocks content',
            self::CONTENT_UPDATE => 'Edit PrettyBlocks content',
            self::TRANSLATIONS_UPDATE => 'Edit the translation guidelines',
            self::FEATURES_UPDATE => 'Update product features and values',
            self::FEATURES_DELETE => 'Delete product features and values',
            self::ATTRIBUTES_READ => 'Read attributes (combination options)',
            self::ATTRIBUTES_CREATE => 'Create attributes and their values',
            self::ATTRIBUTES_UPDATE => 'Update attributes and their values',
            self::ATTRIBUTES_DELETE => 'Delete attributes and their values',
            self::BRANDS_READ => 'Read brands',
            self::BRANDS_CREATE => 'Create brands',
            self::BRANDS_UPDATE => 'Update brands',
            self::BRANDS_DELETE => 'Delete brands',
            self::SUPPLIERS_READ => 'Read suppliers',
            self::SUPPLIERS_CREATE => 'Create suppliers',
            self::SUPPLIERS_UPDATE => 'Update suppliers',
            self::SUPPLIERS_DELETE => 'Delete suppliers',
            self::TAX_RULES_READ => 'Read taxes and tax rules',
            self::TAX_RULES_CREATE => 'Create tax rules',
            self::ATTACHMENTS_READ => 'Read product attachments (files)',
            self::STOCK_READ => 'Read stock and stock movements',
            self::STOCK_UPDATE => 'Change stock quantities',
            self::PRICE_RULES_READ => 'Read catalog price rules',
            self::PRICE_RULES_CREATE => 'Create catalog price rules',
            self::PRICE_RULES_UPDATE => 'Update catalog price rules',
            self::PRICE_RULES_DELETE => 'Delete catalog price rules',
            self::CUSTOMER_GROUPS_READ => 'Read customer groups',
            self::ORDERS_REFUND => 'Refund, return and cancel order products',
            self::ORDER_STATUSES_READ => 'Read order and return statuses',
            self::ORDER_STATUSES_CREATE => 'Create order and return statuses',
            self::ORDER_STATUSES_UPDATE => 'Update order and return statuses',
            self::ORDER_STATUSES_DELETE => 'Delete order and return statuses',
            self::CARRIERS_READ => 'Read carriers',
            self::CARTS_READ => 'Read shopping carts (abandoned carts)',
            self::SEO_READ => 'Read SEO settings and audit public pages',
            self::SEO_UPDATE => 'Update SEO settings, robots.txt and llms.txt',
            self::MODULES_READ => 'Read installed modules',
            self::MODULES_UPDATE => 'Enable or disable modules',
            self::MENU_READ => 'Read the main menu',
            self::MENU_UPDATE => 'Edit the main menu',
            self::THEME_READ => 'Read the theme and page layouts',
            self::THEME_UPDATE => 'Change page layouts',
            self::CACHE_READ => 'Read performance and cache settings',
            self::CACHE_CLEAR => 'Clear the cache',
            self::CUSTOMER_SERVICE_READ => 'Read customer service threads (messages need personal data)',
            self::CUSTOMER_SERVICE_UPDATE => 'Change customer service threads (status, read, private notes)',
            self::CUSTOMER_SERVICE_REPLY => 'Reply to customers by e-mail (customer service)',
            self::MERCHANDISE_RETURNS_READ => 'Read merchandise returns (customer explanations need personal data)',
            self::MERCHANDISE_RETURNS_UPDATE => 'Change the status of merchandise returns (e-mails the customer)',
            self::MERCHANDISE_RETURNS_DELETE => 'Remove products from merchandise returns',
            self::CARRIERS_UPDATE => 'Update carriers and shipping costs',
            self::SHIPPING_UPDATE => 'Update shipping preferences (free shipping, handling, default carrier)',
            self::PRODUCT_COMMENTS_READ => 'Read product reviews (reviewer names need personal data)',
            self::PRODUCT_COMMENTS_MODERATE => 'Moderate product reviews (approve, delete, clear reports; also needs Read installed modules)',
            self::CUSTOMER_MESSAGES_SEND => 'Send thank-you and goodwill e-mails to customers, with their cart rule',
        };
    }

    /**
     * Capabilities enabled on a fresh install: read-only, personal data masked.
     * The administrator opens write rights explicitly.
     *
     * @return list<self>
     */
    public static function defaults(): array
    {
        return [
            self::PRODUCTS_READ,
            self::CUSTOMERS_READ,
            self::CART_RULES_READ,
            self::ORDERS_READ,
            self::STATS_READ,
            self::CMS_READ,
            self::CONTENT_READ,
            self::ATTRIBUTES_READ,
            self::BRANDS_READ,
            self::SUPPLIERS_READ,
            self::STOCK_READ,
            self::CARRIERS_READ,
            self::SEO_READ,
        ];
    }

    /**
     * Ready-made sets for the settings and token pages, so nobody has to tick 25 boxes.
     *
     * @return array<string, list<self>>
     */
    public static function presets(): array
    {
        $catalog = [
            self::PRODUCTS_READ, self::PRODUCTS_CREATE, self::PRODUCTS_UPDATE, self::PRODUCTS_DELETE,
            self::CATEGORIES_CREATE, self::CATEGORIES_UPDATE, self::CATEGORIES_DELETE, self::FEATURES_CREATE,
            self::CART_RULES_READ, self::CART_RULES_CREATE, self::CART_RULES_UPDATE, self::CART_RULES_DELETE,
            self::CMS_READ, self::CMS_CREATE, self::CMS_UPDATE, self::CMS_DELETE,
            self::CONTENT_READ, self::CONTENT_UPDATE, self::TRANSLATIONS_UPDATE,
            self::FEATURES_UPDATE, self::FEATURES_DELETE,
            self::ATTRIBUTES_READ, self::ATTRIBUTES_CREATE, self::ATTRIBUTES_UPDATE, self::ATTRIBUTES_DELETE,
            self::BRANDS_READ, self::BRANDS_CREATE, self::BRANDS_UPDATE, self::BRANDS_DELETE,
            self::SUPPLIERS_READ, self::SUPPLIERS_CREATE, self::SUPPLIERS_UPDATE, self::SUPPLIERS_DELETE,
            self::TAX_RULES_READ, self::ATTACHMENTS_READ, self::STOCK_READ, self::STOCK_UPDATE,
            self::PRICE_RULES_READ, self::PRICE_RULES_CREATE, self::PRICE_RULES_UPDATE, self::PRICE_RULES_DELETE,
            self::SEO_READ, self::SEO_UPDATE, self::MENU_READ, self::THEME_READ, self::CACHE_READ,
        ];

        return [
            'read' => self::defaults(),
            'catalog' => array_values(array_unique(array_merge(self::defaults(), $catalog), SORT_REGULAR)),
            'full' => self::cases(),
        ];
    }

    /**
     * Builds a de-duplicated list from raw values, silently ignoring unknown ones
     * (a capability removed in a later version must not break stored tokens).
     *
     * @param iterable<mixed> $values
     *
     * @return list<self>
     */
    public static function fromValues(iterable $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                continue;
            }
            $capability = self::tryFrom($value);
            if (null !== $capability) {
                $result[$capability->value] = $capability;
            }
        }

        return array_values($result);
    }

    /**
     * @param list<self> $capabilities
     *
     * @return list<string>
     */
    public static function toValues(array $capabilities): array
    {
        return array_values(array_map(static fn (self $capability): string => $capability->value, $capabilities));
    }

    /**
     * @param list<self> $left
     * @param list<self> $right
     *
     * @return list<self>
     */
    public static function intersect(array $left, array $right): array
    {
        $rightValues = self::toValues($right);

        return array_values(array_filter(
            $left,
            static fn (self $capability): bool => in_array($capability->value, $rightValues, true)
        ));
    }
}
