<?php

declare(strict_types=1);

/**
 * CI only: turns the test shop into a multistore, then prints the shops the multistore tests use,
 * with an MCP access key of employee #1 for each. Run after issue-token.php, from the shop root, as
 * the web server user:
 *
 *   php /tmp/mmcp-ci/setup-multistore.php <domain of the test shop, port included>
 *
 * - "second": a shop in the default group (stock and customers not shared), on shop2.<domain>.
 * - "shared": a shop of a group that shares its stock ("Shared stock", customers not shared), on
 *   shop3.<domain>, with "other_shop", a second shop of that group (shop4.<domain>, no token).
 *
 * Each shop gets every piece of data of shop 1, copied as the back office does it
 * (Shop::copyShopData): products, prices, stock, carriers, modules. The core does not copy the stock
 * into a group that shares it: the mugs 6, 7 and 8 get a stock of 300 in that group. The shops with
 * a token get a customer with an address in France, like the demo customer of shop 1.
 * Rerunnable: what exists is kept, and each step is checked on its own, so that a rerun completes a
 * setup that stopped halfway.
 * Still PHP 7.4: the 1.7.8 job runs it too.
 */
define('_PS_ADMIN_DIR_', getcwd() . '/admin-dev');
require getcwd() . '/config/config.inc.php';
require getcwd() . '/modules/mintymcpserver/vendor/autoload.php';

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Service\TokenIssuer;

const SHARED_GROUP_NAME = 'Shared stock';
const SHARED_STOCK_PRODUCTS = [6, 7, 8];
const SHARED_STOCK_QUANTITY = 300;

$fail = static function (string $message): void {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

/**
 * The shop of that name, created in that group on that domain with the data of shop 1 when missing.
 */
$ensureShop = static function (string $name, int $idGroup, string $domain) use ($fail): int {
    $first = new Shop(1);
    $idShop = (int) Shop::getIdByName($name);
    if (0 === $idShop) {
        $shop = new Shop();
        $shop->name = $name;
        $shop->id_shop_group = $idGroup;
        $shop->id_category = (int) $first->id_category;
        $shop->theme_name = $first->theme_name;
        $shop->active = true;
        if (!$shop->add()) {
            $fail(sprintf('The shop "%s" could not be created.', $name));
        }
        $idShop = (int) $shop->id;
    }
    // Set once the data of shop 1 is copied: copyShopData() only does INSERT IGNORE, a rerun is safe.
    $copied = 'MMCP_CI_SHOP_' . $idShop . '_COPIED';
    if (!Configuration::getGlobalValue($copied)) {
        // Every table, as the back office with every box ticked: without a list, copyShopData() adds
        // "currency" to an empty one and copies the currencies only. It reads the categories of the
        // back-office form for product_shop: none here.
        $_POST['categoryBox'] = [];
        (new Shop($idShop))->copyShopData(1, array_fill_keys(array_keys(Shop::getAssoTables()), true));
        Configuration::updateGlobalValue($copied, 1);
    }
    if (!Db::getInstance()->getValue('SELECT id_shop_url FROM ' . _DB_PREFIX_ . 'shop_url WHERE id_shop = ' . $idShop)) {
        $url = new ShopUrl();
        $url->id_shop = $idShop;
        $url->domain = $domain;
        $url->domain_ssl = $domain;
        $url->physical_uri = $first->physical_uri;
        $url->virtual_uri = '';
        $url->main = true;
        $url->active = true;
        if (!$url->add()) {
            $fail(sprintf('The URL of the shop "%s" could not be created.', $name));
        }
    }

    return $idShop;
};

/**
 * The customer of that shop with an address in France, created when missing.
 *
 * @return array{0: int, 1: int} [id_customer, id_address]
 */
$ensureCustomer = static function (int $idShop, string $email) use ($fail): array {
    // Not Customer::getCustomersByEmail(): it only looks in the shop of the context, the first one.
    $idCustomer = (int) Db::getInstance()->getValue('SELECT id_customer FROM ' . _DB_PREFIX_ . 'customer WHERE email = \'' . pSQL($email) . '\' AND id_shop = ' . $idShop . ' AND deleted = 0');
    if (0 === $idCustomer) {
        $customer = new Customer();
        $customer->id_shop = $idShop;
        $customer->id_shop_group = (int) (new Shop($idShop))->id_shop_group;
        $customer->firstname = 'Multistore';
        $customer->lastname = 'Customer';
        $customer->email = $email;
        $customer->passwd = Tools::hash(Tools::passwdGen(16));
        $customer->id_default_group = (int) Configuration::get('PS_CUSTOMER_GROUP');
        if (!$customer->add()) {
            $fail(sprintf('The customer %s could not be created.', $email));
        }
        $customer->updateGroup([(int) $customer->id_default_group]);
        $idCustomer = (int) $customer->id;
    }
    $idAddress = (int) Address::getFirstCustomerAddressId($idCustomer);
    if (0 === $idAddress) {
        $address = new Address();
        $address->id_customer = $idCustomer;
        $address->id_country = (int) Country::getByIso('FR');
        $address->alias = 'Multistore';
        $address->firstname = 'Multistore';
        $address->lastname = 'Customer';
        $address->address1 = '1 rue de la Paix';
        $address->postcode = '75002';
        $address->city = 'Paris';
        if (!$address->add()) {
            $fail(sprintf('The address of the customer %s could not be created.', $email));
        }
        $idAddress = (int) $address->id;
    }

    return [$idCustomer, $idAddress];
};

$domain = $argv[1] ?? '';
if ('' === $domain) {
    fwrite(STDERR, "usage: setup-multistore.php <domain of the test shop>\n");
    exit(1);
}

$idSecond = $ensureShop('Second shop', (int) (new Shop(1))->id_shop_group, 'shop2.' . $domain);

$idSharedGroup = (int) ShopGroup::getIdByName(SHARED_GROUP_NAME);
if (0 === $idSharedGroup) {
    // share_stock cannot change once the group has shops: it is set at creation.
    $group = new ShopGroup();
    $group->name = SHARED_GROUP_NAME;
    $group->share_stock = true;
    $group->share_customer = false;
    $group->share_order = false;
    $group->active = true;
    if (!$group->add()) {
        $fail('The shop group sharing its stock could not be created.');
    }
    $idSharedGroup = (int) $group->id;
}
$idShared = $ensureShop('Shared stock A', $idSharedGroup, 'shop3.' . $domain);
$idSharedOther = $ensureShop('Shared stock B', $idSharedGroup, 'shop4.' . $domain);
foreach (SHARED_STOCK_PRODUCTS as $idProduct) {
    $row = 'SELECT id_stock_available FROM ' . _DB_PREFIX_ . 'stock_available WHERE id_product = ' . $idProduct
        . ' AND id_product_attribute = 0 AND id_shop = 0 AND id_shop_group = ' . $idSharedGroup;
    if (!Db::getInstance()->getValue($row)) {
        // Writes the row of the group (id_shop 0), as the group shares its stock. No stock movement:
        // on 9.0 and 9.1, saving it needs an employee in the context, which a CLI script has not.
        StockAvailable::setQuantity($idProduct, 0, SHARED_STOCK_QUANTITY, $idShared, false);
    }
    if (!Db::getInstance()->getValue($row)) {
        $fail(sprintf('No stock of product %d in the group sharing its stock.', $idProduct));
    }
}

Configuration::updateGlobalValue('PS_MULTISHOP_FEATURE_ACTIVE', 1);
// The rewrite rules of the friendly URLs (/module/mintymcpserver/mcp) are written per shop domain.
if (!Tools::generateHtaccess()) {
    $fail('The .htaccess file could not be written.');
}

$all = array_map(static function ($capability) {
    return $capability->value;
}, Capability::cases());
$employee = new Employee(1);
$settings = new ModuleSettings();
$issuer = new TokenIssuer(new TokenRepository(Db::getInstance()), new AccessResolver($settings, new EmployeePermissionChecker()), $settings);
$shop = static function (int $idShop, string $email, string $shopDomain) use ($ensureCustomer, $issuer, $employee, $all): array {
    [$idCustomer, $idAddress] = $ensureCustomer($idShop, $email);

    return [
        'id_shop' => $idShop,
        'domain' => $shopDomain,
        'id_customer' => $idCustomer,
        'id_address' => $idAddress,
        'key' => $issuer->issue($employee, $idShop, 'ci-shop-' . $idShop, $all, 30, null)->plainSecret,
    ];
};

// One line, read by multistore.sh.
echo json_encode([
    'second' => $shop($idSecond, 'second-shop@example.com', 'shop2.' . $domain),
    'shared' => $shop($idShared, 'shared-stock@example.com', 'shop3.' . $domain) + [
        'id_shop_group' => $idSharedGroup,
        'other_shop' => $idSharedOther,
    ],
]), "\n";
