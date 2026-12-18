<?php

declare(strict_types=1);

/*
 * Names of PrestaShop 8 / 9 that PrestaShop 1.7.8 spells differently, renamed by Rector (rector.php)
 * on the syntax tree. leftovers.php then checks that none of the old names is left in the build:
 * a rename that matches nothing must not go unnoticed.
 */
return [
    'classes' => [
        // PrestaShop 8.1.0 moved the class index generator into a namespace (prestashop/autoload).
        'PrestaShop\Autoload\PrestashopAutoload' => 'PrestaShopAutoload',
        // The 1.7.8 order handlers and refund services take the Symfony 3.4 translator.
        'Symfony\Contracts\Translation\TranslatorInterface' => 'Symfony\Component\Translation\TranslatorInterface',
    ],
    'constants' => [
        // _PS_PRODUCT_IMG_DIR_ from PrestaShop 8.0.
        '_PS_PRODUCT_IMG_DIR_' => '_PS_PROD_IMG_DIR_',
    ],
    'methods' => [
        // Same lookup (order carrier first); renamed in PrestaShop 8.0.
        ['Order', 'getShippingNumber', 'getWsShippingNumber'],
    ],
];
