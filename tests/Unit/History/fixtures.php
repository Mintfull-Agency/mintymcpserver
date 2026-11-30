<?php

declare(strict_types=1);

/*
 * Plain objects standing for ObjectModel classes in the history tests. Global and outside the
 * module namespace on purpose: ChangeRecording ignores the module's own classes.
 */

if (!class_exists('HistoryTestProduct')) {
    class HistoryTestProduct
    {
        public int $id = 0;
        /** @var array<int, string|null> */
        public array $name = [];
        public string|int|float|bool|null $price = null;
        public string|int|bool|null $active = null;
        public ?string $date_upd = null;
        public ?string $passwd = null;
        public ?string $nleft = null;
        /** @var list<int> */
        public array $id_shop_list = [];
    }
}

if (!class_exists('HistoryTestEmployee')) {
    class HistoryTestEmployee
    {
        public int $id = 0;
        public ?string $lastname = null;
    }
}

// Stock (phase 2): ChangeRecording recognises the stock lines by the core class name.
if (!class_exists('StockAvailable')) {
    class StockAvailable
    {
        public int $id = 0;
        public int $id_product = 0;
        public int $id_product_attribute = 0;
        public int $id_shop = 1;
        public int $id_shop_group = 0;
        public int $quantity = 0;
    }
}

if (!class_exists('HistoryTestBrand')) {
    /** A light object: its deletion can be undone (FakeShopObjects::$restorable). */
    class HistoryTestBrand extends HistoryTestProduct
    {
    }
}

if (!class_exists('Address')) {
    /** A customer address: its id_customer is what the GDPR clean-up follows. */
    class Address
    {
        public int $id = 0;
        public int $id_customer = 0;
        public ?string $lastname = null;
        public ?string $price = null;
    }
}

if (!class_exists('HistoryTestOwnedObject')) {
    /** An object model holding data of a customer (id_customer), for the 1.2.1 owner backfill. */
    class HistoryTestOwnedObject extends ObjectModel
    {
        /** @var array<string, mixed> */
        public static $definition = [
            'table' => 'history_owned_object',
            'primary' => 'id_history_owned_object',
            'fields' => ['id_customer' => ['type' => self::TYPE_INT]],
        ];
    }
}
