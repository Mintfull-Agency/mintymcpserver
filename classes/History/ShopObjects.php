<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Everything the history needs from PrestaShop: load, save and delete objects, read and write
 * configuration. Kept behind an interface so the recording and revert rules are unit tested.
 */
interface ShopObjects
{
    /**
     * Fields of an ObjectModel class (its $definition['fields']), or null when the class is not one.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public function fields(string $class): ?array;

    /**
     * The object as stored now (all languages, values of that shop), or null when it does not exist.
     */
    public function load(string $class, int $id, int $idShop): ?object;

    /**
     * Saves an object loaded by load(), for that shop only, writing only the given fields
     * (ObjectDiff::fieldsToUpdate()): the other fields, languages and shops keep their values.
     *
     * @param array<string, bool|array<int, bool>> $fields
     */
    public function save(object $object, int $idShop, array $fields): bool;

    public function delete(object $object): bool;

    /**
     * Whether the employee manages every one of these shops (ShopAuthority), as the tools require
     * before they write; [] means every shop of the installation (a global value).
     *
     * @param list<int> $shopIds
     */
    public function mayManageShops(array $shopIds, int $idEmployee): bool;

    /**
     * Products that use the object now (a feature value, a category, a brand, a supplier), so
     * that undoing its creation does not take it off them; [] for any other class.
     *
     * @return list<int>
     */
    public function productsUsing(string $class, int $id): array;

    /**
     * Shops whose management an undo of this object needs, as the forward tools require them:
     * its *_shop rows, or for classes without one, the shops of its cart rule restriction, of its
     * customer, of its own id_shop... [] means every shop (unrestricted or unknown).
     *
     * @return list<int>
     */
    public function authorityShops(string $class, int $id): array;

    /**
     * Whether a value that must stay unique (cart rule code, customer e-mail) is held by another
     * object now: putting it back would create a duplicate.
     */
    public function valueTaken(string $class, int $id, string $field, ?string $value): bool;

    /**
     * Other objects that the object would clash with if it had these field values: a manual specific
     * price for the same product, buyers and quantity at an overlapping time (PrestaShop would pick one
     * by its dates only, or refuse the row on its unique key). Other classes: none.
     *
     * @param array<string, mixed> $fields raw values, as a snapshot or ObjectDiff::read() gives them
     *
     * @return list<int> their ids
     */
    public function clashingObjects(string $class, int $id, array $fields): array;

    /**
     * What the history shows for the object: its name in that language, or its reference.
     */
    public function label(object $object, int $idLang): string;

    /**
     * The level Configuration::updateValue() writes at when given these arguments.
     *
     * @return array{0: int, 1: int} [id_shop_group, id_shop]
     */
    public function configurationScope(?int $idShopGroup, ?int $idShop): array;

    public function configurationValue(string $key, bool $multilingual, int $idShopGroup, int $idShop): ConfigurationValue;

    public function restoreConfiguration(string $key, ConfigurationValue $value, int $idShopGroup, int $idShop): bool;

    // ---- Product links (categories, tags, related products, features, carriers) ----

    /**
     * The links of one kind (ProductLinks::KINDS) of a product, as ProductLinks describes them, or
     * null when the product does not exist. Categories, tags and features are global in PrestaShop;
     * related products are those that belong to $idShop, carriers those ticked on $idShop.
     *
     * @return array<string, mixed>|null
     */
    public function productLinks(int $idProduct, string $kind, int $idShop): ?array;

    /**
     * Rewrites the links of one kind of a product as given, through the writers the tools use.
     *
     * @param array<string, mixed> $links as productLinks() returned them
     */
    public function restoreProductLinks(int $idProduct, string $kind, array $links, int $idShop): bool;

    /**
     * The ids among $ids that no longer exist: categories, products (related products), feature
     * values or carrier references (no carrier left with it), by kind of links.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function missingLinkTargets(string $kind, array $ids): array;

    /**
     * Why PrestaShop cannot take the product off that shop now (ProductShopPlan::SKIP_*), or null.
     */
    public function shopRemovalRefusal(int $idProduct, int $idShop): ?string;

    /**
     * Name of the product in that language and shop, for the history ('' when unknown).
     */
    public function productName(int $idProduct, int $idShop, int $idLang): string;

    // ---- end of product links ----

    // --- Deletions that can be undone (phase 2): DeletionPolicy, DeletionSnapshot ---

    /**
     * Full state of an object about to be deleted (DeletionSnapshot), read at actionObjectDeleteBefore,
     * or why it cannot be recreated (DeletionPolicy::REASON_*).
     *
     * @return array{snapshot: array<string, mixed>|null, reason: string|null}
     */
    public function snapshot(object $object, int $idShop): array;

    /**
     * Whether a row with this id exists, on any shop.
     */
    public function exists(string $class, int $id): bool;

    /**
     * Shops the object belongs to; [] when its class is not per shop (or it does not exist).
     *
     * @return list<int>
     */
    public function shopsOf(string $class, int $id): array;

    /**
     * What stands in the way of recreate() now (DeletionPolicy::CONFLICT_*).
     *
     * @param array<string, mixed> $snapshot
     *
     * @return list<array{reason: string, field?: string, ids?: list<int>}>
     */
    public function recreateConflicts(string $class, int $id, array $snapshot): array;

    /**
     * Recreates a deleted object with the same id, its languages, shops and linked rows. The core
     * add() runs actionObjectAddAfter, so the recreation is recorded as a creation.
     *
     * @param array<string, mixed> $snapshot
     *
     * @throws \RuntimeException when it could not be recreated
     */
    public function recreate(string $class, int $id, array $snapshot, int $idShop): void;

    /**
     * Deletes the object from these shops only (all of them: the whole object).
     *
     * @param list<int> $shops
     */
    public function deleteFromShops(object $object, array $shops, int $idShop): bool;

    // ---- Carriers ----

    /**
     * The settings (Shipping\CarrierState) of the version in use of a carrier, by id_reference, on
     * that shop; null when no version of it is in use any more.
     *
     * @return array<string, mixed>|null
     */
    public function carrierState(int $idReference, int $idShop): ?array;

    /**
     * Applies recorded settings to the version in use of a carrier, as any edit (it may copy the
     * carrier to a new id_carrier, by the rule of the PrestaShop version).
     *
     * @param array<string, mixed> $state
     * @param list<string> $keys settings to put back (those the change touched): the others stay as they are now
     *
     * @throws \RuntimeException when no version is in use, or the settings could not be written
     */
    public function restoreCarrier(int $idReference, array $state, array $keys, int $idShop): void;

    /**
     * Whether putting these settings back would copy the version in use to a new id_carrier
     * (Shipping\CarrierVersioning), so that the undo preview can say so.
     *
     * @param list<string> $changedKeys settings the undo writes
     */
    public function carrierRestoreCopies(int $idReference, array $changedKeys): bool;

    // ---- end of carriers ----
}
