<?php

declare(strict_types=1);

/**
 * CI only: turns the test shop into a multistore with a second shop, then prints an MCP access key
 * of employee #1 for that shop. Run after issue-token.php, from the shop root, as the web server user:
 *
 *   php /tmp/mmcp-ci/setup-multistore.php <domain of the second shop, port included>
 *
 * The second shop is in the default group (stock and customers not shared), on its own domain, with
 * every piece of data of shop 1 copied as the back office does it (Shop::copyShopData): products,
 * prices, stock, carriers, modules. Its customer has an address in France, like the demo customer of
 * shop 1. Rerunnable: an existing second shop and its customer are kept, and each step is checked on
 * its own, so that a rerun completes a setup that stopped halfway.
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

const SHOP_NAME = 'Second shop';
const CUSTOMER_EMAIL = 'second-shop@example.com';
// Set once the data of shop 1 is copied: copyShopData() only does INSERT IGNORE, a rerun is safe.
const COPIED = 'MMCP_CI_SECOND_SHOP_COPIED';

$domain = $argv[1] ?? '';
if ('' === $domain) {
    fwrite(STDERR, "usage: setup-multistore.php <domain of the second shop>\n");
    exit(1);
}

$fail = static function (string $message): void {
    fwrite(STDERR, $message . "\n");
    exit(1);
};

$first = new Shop(1);
$idShop = (int) Shop::getIdByName(SHOP_NAME);
if (0 === $idShop) {
    $shop = new Shop();
    $shop->name = SHOP_NAME;
    $shop->id_shop_group = (int) $first->id_shop_group;
    $shop->id_category = (int) $first->id_category;
    $shop->theme_name = $first->theme_name;
    $shop->active = true;
    if (!$shop->add()) {
        $fail('The second shop could not be created.');
    }
    $idShop = (int) $shop->id;
}
if ((int) Configuration::getGlobalValue(COPIED) !== $idShop) {
    // Every table, as the back office with every box ticked: without a list, copyShopData() adds
    // "currency" to an empty one and copies the currencies only. It reads the categories of the
    // back-office form for product_shop: none here.
    $_POST['categoryBox'] = [];
    (new Shop($idShop))->copyShopData(1, array_fill_keys(array_keys(Shop::getAssoTables()), true));
    Configuration::updateGlobalValue(COPIED, $idShop);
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
        $fail('The URL of the second shop could not be created.');
    }
}
Configuration::updateGlobalValue('PS_MULTISHOP_FEATURE_ACTIVE', 1);
// The rewrite rules of the friendly URLs (/module/mintymcpserver/mcp) are written per shop domain.
if (!Tools::generateHtaccess()) {
    $fail('The .htaccess file could not be written.');
}

// Not Customer::getCustomersByEmail(): it only looks in the shop of the context, the first one.
$idCustomer = (int) Db::getInstance()->getValue('SELECT id_customer FROM ' . _DB_PREFIX_ . 'customer WHERE email = \'' . pSQL(CUSTOMER_EMAIL) . '\' AND id_shop = ' . $idShop . ' AND deleted = 0');
if (0 === $idCustomer) {
    $customer = new Customer();
    $customer->id_shop = $idShop;
    $customer->id_shop_group = (int) (new Shop($idShop))->id_shop_group;
    $customer->firstname = 'Second';
    $customer->lastname = 'Shop';
    $customer->email = CUSTOMER_EMAIL;
    $customer->passwd = Tools::hash(Tools::passwdGen(16));
    $customer->id_default_group = (int) Configuration::get('PS_CUSTOMER_GROUP');
    if (!$customer->add()) {
        $fail('The customer of the second shop could not be created.');
    }
    $customer->updateGroup([(int) $customer->id_default_group]);
    $idCustomer = (int) $customer->id;
}
$idAddress = (int) Address::getFirstCustomerAddressId($idCustomer);
if (0 === $idAddress) {
    $address = new Address();
    $address->id_customer = $idCustomer;
    $address->id_country = (int) Country::getByIso('FR');
    $address->alias = 'Second shop';
    $address->firstname = 'Second';
    $address->lastname = 'Shop';
    $address->address1 = '1 rue de la Paix';
    $address->postcode = '75002';
    $address->city = 'Paris';
    if (!$address->add()) {
        $fail('The address of the customer of the second shop could not be created.');
    }
    $idAddress = (int) $address->id;
}

$all = array_map(static function ($capability) {
    return $capability->value;
}, Capability::cases());
$employee = new Employee(1);
$settings = new ModuleSettings();
$issuer = new TokenIssuer(new TokenRepository(Db::getInstance()), new AccessResolver($settings, new EmployeePermissionChecker()), $settings);
// One line, read by run.sh: shop, customer, address, access key.
echo json_encode([
    'id_shop' => $idShop,
    'id_customer' => $idCustomer,
    'id_address' => $idAddress,
    'key' => $issuer->issue($employee, $idShop, 'ci-second-shop', $all, 30, null)->plainSecret,
]), "\n";
