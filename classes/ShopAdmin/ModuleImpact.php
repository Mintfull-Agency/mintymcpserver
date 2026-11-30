<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

/**
 * What the storefront loses when a module stops running on a shop.
 */
final class ModuleImpact
{
    public const SELF = 'mintymcpserver';

    /** Modules whose absence breaks a visible part of a standard shop. */
    private const CRITICAL = [
        'ps_facetedsearch' => 'the filters and product lists of category pages',
        'ps_shoppingcart' => 'the cart button and the add-to-cart confirmation',
        'ps_mainmenu' => 'the main menu',
        'ps_searchbar' => 'the search bar',
        'ps_customersignin' => 'the sign-in link of the header',
        'ps_accounts' => 'the PrestaShop account link that PrestaShop Checkout and other services need',
        'prettyblocks' => 'the page content built with PrettyBlocks',
        'ps_emailalerts' => 'the order notification emails to the merchant and stock alerts',
    ];

    /**
     * Why disabling the module hurts the shop; empty when nothing known is at stake.
     *
     * @param list<string> $paymentModules
     * @param list<string> $carrierModules
     *
     * @return list<string>
     */
    public static function ofDisabling(string $name, array $paymentModules, array $carrierModules): array
    {
        $impact = [];
        if (in_array($name, $paymentModules, true)) {
            $impact[] = 'It is a payment module: customers can no longer pay with it, and with no payment module left nobody can order.';
        }
        if (in_array($name, $carrierModules, true)) {
            $impact[] = 'It computes the price of an active carrier: that carrier is no longer offered at checkout.';
        }
        if (isset(self::CRITICAL[$name])) {
            $impact[] = sprintf('It runs %s: they disappear from the storefront.', self::CRITICAL[$name]);
        }

        return $impact;
    }
}
