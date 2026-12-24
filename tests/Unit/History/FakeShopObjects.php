<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ConfigurationValue;
use Mintfull\MintyMcpServer\History\DeletionPolicy;
use Mintfull\MintyMcpServer\History\DeletionSnapshot;
use Mintfull\MintyMcpServer\History\ObjectDiff;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Mintfull\MintyMcpServer\History\ShopObjects;
use Mintfull\MintyMcpServer\Shipping\CarrierState;

require_once __DIR__ . '/fixtures.php';

/**
 * In-memory shop: objects by class and id, configuration values by key and level.
 */
final class FakeShopObjects implements ShopObjects
{
    public const FIELDS = [
        'name' => ['lang' => true],
        'price' => [],
        'active' => [],
        'date_upd' => [],
        'passwd' => [],
        'nleft' => [],
    ];

    /** Stock (phase 2): fields of the StockAvailable lines. */
    public const STOCK_FIELDS = [
        'id_product' => [],
        'id_product_attribute' => [],
        'id_shop' => [],
        'id_shop_group' => [],
        'quantity' => [],
    ];

    /** @var array<string, array<int, object>> stored copies, by class then id */
    public array $objects = [];

    /** @var array<string, ConfigurationValue> by "key:group:shop" */
    public array $configuration = [];

    /** @var list<string> */
    public array $saved = [];

    /** @var list<string> */
    public array $deleted = [];

    /** @var list<array<string, bool|array<int, bool>>> fields given to each save */
    public array $savedFields = [];



    public bool $failSaves = false;

    // ---- Carriers ----
    /** @var array<int, array<string, mixed>> settings of the version in use, by id_reference */
    public array $carriers = [];

    /** @var list<array{reference: int, state: array<string, mixed>, keys: list<string>}> calls to restoreCarrier() */
    public array $restoredCarriers = [];

    /** Id given to the version restoreCarrier() writes (0: the same version). */
    public int $nextCarrierVersion = 0;

    /** What carrierRestoreCopies() answers. */
    public bool $carrierRestoreCopies = false;
    // ---- end of carriers ----

    // ---- Product links ----
    /** @var array<int, array<string, array<string, mixed>>> link sets by product id, then kind (a product without links: []) */
    public array $links = [];

    /** @var array<int, string> product names, by id */
    public array $productNames = [];

    /** @var list<int> ids that productLinks targets no longer find */
    public array $missingTargets = [];

    /** @var list<string> "id_product:kind" rewritten by restoreProductLinks() */
    public array $restoredLinks = [];

    private int $nextCustomValue = 900;
    // ---- end of product links ----

    // --- Deletions (phase 2) ---

    /** @var list<string> classes whose deletion can be undone */
    public array $restorable = ['HistoryTestBrand'];

    /** @var array<string, list<int>> shops by "class:id" */
    public array $shops = [];

    /** @var list<string> what a recreation of a light object does not give back */
    public array $notRestored = [];

    /** @var list<string> */
    public array $recreated = [];

    /** @var list<array{0: string, 1: list<int>}> */
    public array $deletedFromShops = [];

    public function put(object $object): void
    {
        $this->objects[get_class($object)][(int) $object->id] = clone $object;
    }

    public function fields(string $class): ?array
    {
        if ('StockAvailable' === $class) {
            return self::STOCK_FIELDS;
        }

        return in_array($class, ['HistoryTestProduct', 'HistoryTestEmployee', 'Employee', 'Product', 'HistoryTestBrand', 'Address'], true) ? self::FIELDS : null;
    }

    public function load(string $class, int $id, int $idShop): ?object
    {
        $object = $this->objects[$class][$id] ?? null;

        return null === $object ? null : clone $object;
    }

    public function save(object $object, int $idShop, array $fields): bool
    {
        $this->savedFields[] = $fields;
        if ($this->failSaves) {
            return false;
        }
        // As ObjectModel::update() runs actionObjectUpdateBefore.
        ChangeCapture::active()?->objectWillChange($object);
        $this->saved[] = get_class($object) . ':' . $object->id;
        $this->put($object);

        return true;
    }

    public function delete(object $object): bool
    {
        ChangeCapture::active()?->objectWillBeDeleted($object);
        $this->deleted[] = get_class($object) . ':' . $object->id;
        unset($this->objects[get_class($object)][(int) $object->id], $this->shops[get_class($object) . ':' . $object->id]);

        return true;
    }

    /** @var bool what mayManageShops() answers */
    public bool $managesShops = true;

    /** @var list<int>|null shops the employee manages; when set, mayManageShops() answers from it ([] asked = every shop) */
    public ?array $managedShopIds = null;

    /** @var array<string, list<int>> what authorityShops() answers, by "class:id" ([] by default: every shop) */
    public array $authority = [];

    /** @var list<string> "class.field=value" pairs held by another object */
    public array $taken = [];

    public function authorityShops(string $class, int $id): array
    {
        return $this->authority[$class . ':' . $id] ?? [];
    }

    public function valueTaken(string $class, int $id, string $field, ?string $value): bool
    {
        return in_array($class . '.' . $field . '=' . (string) $value, $this->taken, true);
    }

    /**
     * What clashingObjects() answers: ids of the other objects, by "class:id", when the fields hold
     * every "field=value" pair of the key (one key per entry).
     *
     * @var array<string, array<string, list<int>>>
     */
    public array $clashes = [];

    public function clashingObjects(string $class, int $id, array $fields): array
    {
        foreach ($this->clashes[$class . ':' . $id] ?? [] as $when => $ids) {
            $matches = true;
            foreach (explode('&', $when) as $pair) {
                [$field, $value] = explode('=', $pair, 2);
                $matches = $matches && (string) ($fields[$field] ?? '') === $value;
            }
            if ($matches) {
                return $ids;
            }
        }

        return [];
    }

    /** @var array<string, list<int>> what productsUsing() answers, by "class:id" */
    public array $usedBy = [];

    public function productsUsing(string $class, int $id): array
    {
        return $this->usedBy[$class . ':' . $id] ?? [];
    }

    public function mayManageShops(array $shopIds, int $idEmployee): bool
    {
        if (null !== $this->managedShopIds) {
            return [] !== $shopIds && [] === array_diff($shopIds, $this->managedShopIds);
        }

        return $this->managesShops;
    }

    public function label(object $object, int $idLang): string
    {
        $name = property_exists($object, 'name') ? $object->name : null;

        return is_array($name) ? (string) ($name[$idLang] ?? '') : '';
    }

    public function configurationScope(?int $idShopGroup, ?int $idShop): array
    {
        return [$idShopGroup ?? 1, $idShop ?? 1];
    }

    public function configurationValue(string $key, bool $multilingual, int $idShopGroup, int $idShop): ConfigurationValue
    {
        return $this->configuration[$key . ':' . $idShopGroup . ':' . $idShop] ?? ConfigurationValue::absent();
    }

    public function restoreConfiguration(string $key, ConfigurationValue $value, int $idShopGroup, int $idShop): bool
    {
        $ref = $key . ':' . $idShopGroup . ':' . $idShop;
        if ($value->exists) {
            $this->configuration[$ref] = $value;
        } else {
            unset($this->configuration[$ref]);
        }

        return true;
    }

    // ---- Product links ----

    public function productLinks(int $idProduct, string $kind, int $idShop): ?array
    {
        if (!isset($this->links[$idProduct])) {
            return null;
        }

        return ProductLinks::normalize($kind, $this->links[$idProduct][$kind] ?? []);
    }

    /** @var array<int, string> what shopRemovalRefusal() answers, by shop (ProductShopPlan::SKIP_*) */
    public array $removalRefusals = [];

    public function shopRemovalRefusal(int $idProduct, int $idShop): ?string
    {
        return $this->removalRefusals[$idShop] ?? null;
    }

    public function restoreProductLinks(int $idProduct, string $kind, array $links, int $idShop): bool
    {
        if ($this->failSaves || !isset($this->links[$idProduct])) {
            return false;
        }
        // As the module's writers do before they write.
        ChangeCapture::active()?->productLinksWillChange($idProduct, $kind);
        if (ProductLinks::FEATURES === $kind) {
            // As FeatureWriter: a custom value that is gone is created again, under a new id.
            $current = ProductLinks::normalize($kind, $this->links[$idProduct][$kind] ?? []);
            $wanted = ProductLinks::normalize($kind, $links);
            foreach (ProductLinks::featureWrites($current, $wanted) as $idFeature => $values) {
                $ids = [];
                foreach ($values as $value) {
                    if (is_array($value)) {
                        $id = $this->nextCustomValue++;
                        $current['custom'][$id] = $value;
                        $ids[] = $id;
                    } else {
                        $ids[] = $value;
                        if (isset($wanted['custom'][$value])) {
                            $current['custom'][$value] = $wanted['custom'][$value];
                        }
                    }
                }
                $current['values'][$idFeature] = $ids;
            }
            $links = $current;
        }
        if (ProductLinks::OUT_OF_STOCK === $kind) {
            // As PrestaShopObjects: existing lines only, line by line.
            $current = ProductLinks::normalize($kind, $this->links[$idProduct][$kind] ?? []);
            $links = ['lines' => ProductLinks::outOfStockWrites($current, $links) + $current['lines']];
        }
        $this->links[$idProduct][$kind] = $links;
        $this->restoredLinks[] = $idProduct . ':' . $kind;

        return true;
    }

    // --- Deletions (phase 2) ---

    public function snapshot(object $object, int $idShop): array
    {
        $class = get_class($object);
        $stored = $this->objects[$class][(int) $object->id] ?? null;
        if (!in_array($class, $this->restorable, true) || null === $stored) {
            return ['snapshot' => null, 'reason' => DeletionPolicy::REASON_NOT_LIGHT];
        }
        $shops = $this->shopsOf($class, (int) $object->id);
        $states = [];
        foreach ([] === $shops ? [0] : $shops as $shop) {
            $states[$shop] = ObjectDiff::read($stored, self::FIELDS);
        }

        return ['snapshot' => [
            'shops' => $shops,
            'lang_per_shop' => false,
            'states' => $states,
            'date_add' => '2026-01-02 03:04:05',
            'rows' => [],
            'link_blocks' => [],
            'not_restored' => $this->notRestored,
        ], 'reason' => null];
    }

    public function exists(string $class, int $id): bool
    {
        return isset($this->objects[$class][$id]);
    }

    public function shopsOf(string $class, int $id): array
    {
        return $this->shops[$class . ':' . $id] ?? [];
    }

    public function recreateConflicts(string $class, int $id, array $snapshot): array
    {
        $conflicts = $this->exists($class, $id) ? [['reason' => DeletionPolicy::CONFLICT_EXISTS_AGAIN]] : [];
        $clashes = $this->clashingObjects($class, $id, DeletionSnapshot::stateFor($snapshot, 0)['fields']);
        if ([] !== $clashes) {
            $conflicts[] = ['reason' => DeletionPolicy::CONFLICT_OVERLAPPING_PRICE, 'ids' => $clashes];
        }

        return $conflicts;
    }

    public function recreate(string $class, int $id, array $snapshot, int $idShop): void
    {
        $object = new $class();
        DeletionSnapshot::applyState($object, DeletionSnapshot::stateFor($snapshot, $idShop));
        $object->id = $id;
        $this->put($object);
        if ([] !== DeletionSnapshot::shops($snapshot)) {
            $this->shops[$class . ':' . $id] = DeletionSnapshot::shops($snapshot);
        }
        $this->recreated[] = $class . ':' . $id;
        // As ObjectModel::add() runs actionObjectAddAfter.
        ChangeCapture::active()?->objectCreated($object);
    }

    public function deleteFromShops(object $object, array $shops, int $idShop): bool
    {
        $ref = get_class($object) . ':' . $object->id;
        $this->deletedFromShops[] = [$ref, $shops];
        $left = array_values(array_diff($this->shops[$ref] ?? [], $shops));
        if ([] === $left) {
            return $this->delete($object);
        }
        ChangeCapture::active()?->objectWillBeDeleted($object);
        $this->shops[$ref] = $left;

        return true;
    }

    public function missingLinkTargets(string $kind, array $ids): array
    {
        return array_values(array_intersect($ids, $this->missingTargets));
    }

    public function productName(int $idProduct, int $idShop, int $idLang): string
    {
        return $this->productNames[$idProduct] ?? '';
    }

    // ---- end of product links ----

    public static function stockLine(int $id, int $idProduct, int $idProductAttribute, int $quantity): \StockAvailable
    {
        $line = new \StockAvailable();
        $line->id = $id;
        $line->id_product = $idProduct;
        $line->id_product_attribute = $idProductAttribute;
        $line->quantity = $quantity;

        return $line;
    }

    public static function brand(int $id, string $name, string $price = '0'): \HistoryTestBrand
    {
        $brand = new \HistoryTestBrand();
        $brand->id = $id;
        $brand->name = [1 => $name, 2 => $name . ' EN'];
        $brand->price = $price;
        $brand->active = '1';

        return $brand;
    }

    public static function product(int $id, string $name, string $price, string $active = '1'): \HistoryTestProduct
    {
        $product = new \HistoryTestProduct();
        $product->id = $id;
        $product->name = [1 => $name, 2 => $name . ' EN'];
        $product->price = $price;
        $product->active = $active;
        $product->date_upd = '2026-11-21 10:00:00';

        return $product;
    }

    // ---- Carriers ----

    public function carrierState(int $idReference, int $idShop): ?array
    {
        return $this->carriers[$idReference] ?? null;
    }

    public function restoreCarrier(int $idReference, array $state, array $keys, int $idShop): void
    {
        if (!isset($this->carriers[$idReference])) {
            throw new \RuntimeException('No carrier in use.');
        }
        // As CarrierEditor: the write reports itself to the recording of the call.
        ChangeCapture::active()?->carrierWillChange($idReference);
        $this->restoredCarriers[] = ['reference' => $idReference, 'state' => $state, 'keys' => $keys];
        $current = $this->carriers[$idReference];
        $restored = CarrierState::with($current, CarrierState::only($state, $keys));
        if ($this->nextCarrierVersion > 0) {
            $restored['id_carrier'] = $this->nextCarrierVersion;
        }
        $this->carriers[$idReference] = $restored;
    }

    public function carrierRestoreCopies(int $idReference, array $changedKeys): bool
    {
        return $this->carrierRestoreCopies;
    }

    // ---- end of carriers ----
}
