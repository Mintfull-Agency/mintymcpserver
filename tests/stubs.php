<?php

declare(strict_types=1);

/*
 * Minimal stand-ins for the PrestaShop classes touched by the unit-tested code paths.
 * Business code that needs a real shop is covered by the end-to-end checks in README (Tests).
 */

if (!class_exists('Employee')) {
    class Employee
    {
        public int $id = 0;
        public bool $active = true;
        public int $id_profile = 2;
        public string $firstname = 'Test';
        public string $lastname = 'User';
        public string $email = 'test.user@shop.test';
        public bool $superAdmin = false;

        public function __construct(int $id = 0)
        {
            $this->id = $id;
        }

        public function isSuperAdmin(): bool
        {
            return $this->superAdmin;
        }

        public function hasAuthOnShop(int $idShop): bool
        {
            return 1 === $idShop;
        }
    }
}

if (!class_exists('FileLogger')) {
    /**
     * Levels only: without _PS_ROOT_DIR_, ModuleLogger falls back to the PHP error log.
     */
    class FileLogger
    {
        public const DEBUG = 0;
        public const INFO = 1;
        public const WARNING = 2;
        public const ERROR = 3;
    }
}

if (!class_exists('PrestaShopLogger')) {
    class PrestaShopLogger
    {
        /** @var list<string> */
        public static array $messages = [];

        public static function addLog(string $message, int $severity = 1, mixed ...$rest): bool
        {
            self::$messages[] = $message;

            return true;
        }
    }
}

if (!class_exists('Configuration')) {
    class Configuration
    {
        /** @var array<string, mixed> */
        public static array $values = ['PS_LANG_DEFAULT' => 1, 'PS_CURRENCY_DEFAULT' => 1, 'PS_ALLOW_HTML_IFRAME' => 0];

        public static function get(string $key, mixed ...$rest): mixed
        {
            return self::$values[$key] ?? false;
        }

        public static function getGlobalValue(string $key, ?int $idLang = null): mixed
        {
            return self::$values[$key] ?? false;
        }

        public static function updateGlobalValue(string $key, mixed $values, bool $html = false): bool
        {
            self::$values[$key] = $values;

            return true;
        }

        public static function deleteByName(string $key): bool
        {
            unset(self::$values[$key]);

            return true;
        }

        /** @var list<array{key: string, value: mixed, id_shop_group: int|null, id_shop: int|null}> what updateValue() wrote */
        public static array $written = [];

        public static function updateValue(string $key, mixed $values, bool $html = false, ?int $idShopGroup = null, ?int $idShop = null): bool
        {
            self::$written[] = ['key' => $key, 'value' => $values, 'id_shop_group' => $idShopGroup, 'id_shop' => $idShop];
            if (null === $idShop) {
                self::$values[$key] = $values;
            }

            return true;
        }
    }
}

if (!class_exists('Currency')) {
    class Currency
    {
        public static function getIsoCodeById(int $id): string
        {
            return 'EUR';
        }
    }
}

if (!class_exists('Order')) {
    class Order
    {
        /** id_cart => id_order, what getIdByCartId() finds. */
        public static array $byCart = [];
        public int $id;
        public string $reference = 'XKBKNABJK';
        public float $total_paid_tax_incl = 28.56;
        public int $id_currency = 1;
        public int $id_shop = 1;
        public int $id_lang = 1;
        public int $id_customer = 3;
        public int $id_carrier = 2;
        public int $current_state = 2;
        public int $invoice_number = 123;
        public int $delivery_number = 45;
        /** What getIdOrderCarrier() returns (0: an order without carrier). */
        public static int $idOrderCarrier = 4;

        public function __construct(int $id = 0)
        {
            $this->id = $id;
        }

        public function getIdOrderCarrier(): int
        {
            return self::$idOrderCarrier;
        }

        public function hasInvoice(): bool
        {
            return true;
        }

        /** A collection of one invoice. */
        public function getInvoicesCollection(): object
        {
            return new class () {
                public function getFirst(): OrderInvoice
                {
                    return new OrderInvoice();
                }
            };
        }

        /** A collection of one credit slip. */
        public function getOrderSlipsCollection(): object
        {
            return new class () {
                /**
                 * @return list<object{id: int}>
                 */
                public function getResults(): array
                {
                    return [(object) ['id' => 6]];
                }
            };
        }

        public static function getIdByCartId(int $idCart): int|false
        {
            return self::$byCart[$idCart] ?? false;
        }
    }
}

if (!class_exists('OrderInvoice')) {
    class OrderInvoice
    {
        public static string $formatted = '#IN000123';

        public function getInvoiceNumberFormatted(int $idLang, ?int $idShop = null): string
        {
            return self::$formatted;
        }
    }
}

if (!class_exists('PDF')) {
    class PDF
    {
        public const TEMPLATE_INVOICE = 'Invoice';
        public const TEMPLATE_DELIVERY_SLIP = 'DeliverySlip';
        public const TEMPLATE_ORDER_SLIP = 'OrderSlip';

        public function __construct(mixed $objects, private string $template, mixed $smarty)
        {
        }

        public function render(bool $display = true): string
        {
            return '%PDF ' . $this->template;
        }
    }
}

if (!class_exists('Context')) {
    class Context
    {
        private static ?self $instance = null;
        public ?object $language = null;
        public ?object $smarty = null;

        public static function getContext(): self
        {
            return self::$instance ??= new self();
        }
    }
}

if (!class_exists('Media')) {
    class Media
    {
        public static function clearCache(): void
        {
        }
    }
}

if (!class_exists('Hook')) {
    class Hook
    {
        /** @var list<string> hooks fired, in order */
        public static array $fired = [];

        public static function exec(string $name, array $args = []): void
        {
            self::$fired[] = $name;
        }

        /** No module is hooked. */
        public static function getHookModuleExecList(?string $hookName = null): array
        {
            return [];
        }
    }
}

if (!class_exists('OrderState')) {
    class OrderState
    {
        public int $id;
        public string $name;
        public bool $deleted = false;

        public function __construct(int $id = 0, ?int $idLang = null)
        {
            $this->id = $id;
            $this->name = 'Status ' . $id;
        }
    }
}

if (!class_exists('OrderCarrier')) {
    class OrderCarrier
    {
        public int $id;
        public int $id_carrier = 2;
        public string $tracking_number = '';

        public function __construct(int $id = 0)
        {
            $this->id = $id;
        }
    }
}

if (!class_exists('OrderHistory')) {
    class OrderHistory
    {
        /** @var list<int> the statuses given to orders, in order */
        public static array $states = [];
        public int $id = 0;
        public int $id_order = 0;
        public int $id_employee = 0;

        public function changeIdOrderState(int $idOrderState, Order $order, bool $useExistingPayment = false): void
        {
            self::$states[] = $idOrderState;
        }

        public function addWithemail(bool $autodate = true, array $templateVars = []): bool
        {
            $this->id = 1;

            return true;
        }
    }
}

if (!class_exists('Shop')) {
    class Shop
    {
        public static bool $multistore = false;
        /** Shop groups that share their orders: id_shop_group => ids of their shops. */
        public static array $sharedOrderGroups = [];
        /** id_shop => id_shop_group (1 when not set). */
        public static array $groups = [];

        public int $id = 0;

        public function __construct(?int $id = null)
        {
            $this->id = (int) $id;
        }

        public function getGroup(): \stdClass
        {
            $group = new \stdClass();
            $group->id = self::$groups[$this->id] ?? 1;
            $group->share_order = isset(self::$sharedOrderGroups[$group->id]);

            return $group;
        }

        /**
         * @return list<int>
         */
        /** @var list<int>|null every shop of the installation, what getShops() returns without a group (null: none) */
        public static ?array $allShopIds = null;

        public static function getShops(bool $active = true, ?int $idShopGroup = null, bool $getAsListId = false): array
        {
            if (null === $idShopGroup && null !== self::$allShopIds) {
                return array_combine(self::$allShopIds, self::$allShopIds);
            }

            return self::$sharedOrderGroups[(int) $idShopGroup] ?? [];
        }

        public static function getGroupFromShop(int $idShop, bool $asId = true): int
        {
            return self::$groups[$idShop] ?? 1;
        }

        public static function isFeatureActive(): bool
        {
            return self::$multistore;
        }

        public const CONTEXT_SHOP = 1;
        public const CONTEXT_GROUP = 2;
        public const CONTEXT_ALL = 4;

        /** Last context set: [type, id]. */
        public static array $context = [self::CONTEXT_SHOP, 1];

        public static function setContext(int $type, ?int $id = null): void
        {
            self::$context = [$type, $id];
        }

        public static function getContext(): int
        {
            return self::$context[0];
        }

        public static function getContextShopID(bool $nullValueWithoutMultishop = false): ?int
        {
            return self::CONTEXT_SHOP === self::$context[0] ? self::$context[1] : null;
        }

        public static function getContextShopGroupID(bool $nullValueWithoutMultishop = false): ?int
        {
            return self::CONTEXT_GROUP === self::$context[0] ? self::$context[1] : null;
        }

        public static function getTotalShops(bool $active = true, ?int $idShopGroup = null): int
        {
            return self::$multistore ? 2 : 1;
        }
    }
}

if (!class_exists('Validate')) {
    class Validate
    {
        public static function isLoadedObject(mixed $object): bool
        {
            return is_object($object) && !empty($object->id);
        }

        /** As the core. */
        public static function isTrackingNumber(string $trackingNumber): bool
        {
            return (bool) preg_match('/^[~:#,%&_=\(\)\[\]\.\? \+\-@\/a-zA-Z0-9]+$/', $trackingNumber);
        }

        /** As the core. */
        public static function isMessage(string $message): bool
        {
            return !preg_match('/[<>{}]/i', $message);
        }

        /** As the core: no script, no event attribute (iframes allowed only when asked). */
        public static function isCleanHtml(string $html, bool $allowIframe = false): bool
        {
            return !preg_match('/<[\s]*script|\bon[a-z]+[\s]*=/i', $html) && ($allowIframe || !preg_match('/<[\s]*i?frame/i', $html));
        }

        public static function isEmail(mixed $email): bool
        {
            return is_string($email) && false !== filter_var($email, FILTER_VALIDATE_EMAIL);
        }

        /** As the core: up to 13 digits. */
        public static function isEan13(mixed $ean13): bool
        {
            return !$ean13 || (bool) preg_match('/^[0-9]{0,13}$/', (string) $ean13);
        }

        /** PrestaShop 9.2.1: called by the core with the language and the object only. */
        public static function defaultLanguageRequiredWhenActive(mixed $value, ?int $langId, \ObjectModel $object): bool
        {
            return true;
        }
    }
}

if (!class_exists('Tools')) {
    class Tools
    {
        public static function passwdGen(int $length = 8, string $flag = 'ALPHANUMERIC'): string
        {
            return substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ'), 0, $length);
        }

        public static function clearSmartyCache(): void
        {
        }

        public static function clearXMLCache(): void
        {
        }
    }
}

if (!class_exists('Customer')) {
    class Customer
    {
        public int $id = 0;

        public static function customerIdExistsStatic(int $id): bool
        {
            return 2 === $id;
        }
    }
}

if (!class_exists('ObjectModel')) {
    abstract class ObjectModel
    {
        // Same values as the core.
        public const TYPE_INT = 1;
        public const TYPE_BOOL = 2;
        public const TYPE_STRING = 3;
        public const TYPE_FLOAT = 4;
        public const TYPE_DATE = 5;
        public const TYPE_HTML = 6;
        public const TYPE_NOTHING = 7;
        public const TYPE_SQL = 8;

        /** @var array<string, mixed> */
        public static $definition = ['fields' => []];

        /**
         * @return array<string, mixed>
         */
        public static function getDefinition(mixed $class): array
        {
            return (is_object($class) ? $class::class : $class)::$definition;
        }
    }
}

if (!class_exists('Language')) {
    class Language
    {
        public static function getIsoById(int $id): string
        {
            return 'fr';
        }
    }
}

if (!class_exists('CartRule')) {
    class CartRule extends ObjectModel
    {
        /** @var array<string, mixed> */
        public static $definition = ['fields' => ['name' => ['lang' => true, 'required' => true, 'size' => 254]]];

        /** @var list<self> */
        public static array $deleted = [];
        public static int $nextId = 10;

        public int $id = 0;
        /** @var array<int, string> */
        public array $name = [];
        public string $description = '';
        public string $code = '';
        public string $date_from = '';
        public string $date_to = '';
        public int $quantity = 0;
        public int $quantity_per_user = 0;
        public int $priority = 1;
        public bool $partial_use = true;
        public bool $highlight = false;
        public bool $active = true;
        public float $minimum_amount = 0;
        public bool $minimum_amount_tax = false;
        public bool $minimum_amount_shipping = false;
        public int $minimum_amount_currency = 1;
        public int $reduction_currency = 1;
        public bool $reduction_tax = false;
        public float $reduction_percent = 0;
        public float $reduction_amount = 0;
        public int $reduction_product = 0;
        public bool $free_shipping = false;
        public int $gift_product = 0;
        public int $id_customer = 0;
        public bool $shop_restriction = false;

        public function __construct(?int $id = null)
        {
            $this->id = (int) $id;
        }

        public function validateFields(bool $die = true, bool $errorReturn = false): bool
        {
            return true;
        }

        public function validateFieldsLang(bool $die = true, bool $errorReturn = false): bool
        {
            return true;
        }

        public function add(): bool
        {
            $this->id = self::$nextId++;

            return true;
        }

        public function update(): bool
        {
            return true;
        }

        public function delete(): bool
        {
            self::$deleted[] = $this;

            return true;
        }
    }
}

if (!class_exists('Product')) {
    class Product extends ObjectModel
    {
        /** @var array<string, mixed> */
        public static $definition = ['fields' => []];

        /** @var array<int, float> id_product => price tax excluded the constructor loads */
        public static array $prices = [];
        public static bool $withCombinations = false;

        public ?int $id = null;
        public string $product_type = 'standard';
        public bool $is_virtual = false;
        public bool $cache_is_pack = false;
        public float $ecotax = 0.0;
        public float $price = 0.0;

        public function __construct(?int $id = null, mixed ...$rest)
        {
            $this->id = $id;
            $this->price = self::$prices[(int) $id] ?? 0.0;
        }

        public function hasCombinations(): bool
        {
            return self::$withCombinations;
        }

        public function getProductType(): string
        {
            return $this->product_type;
        }
    }
}

// --- stock ---

if (!class_exists('PrestaShopException')) {
    class PrestaShopException extends Exception
    {
    }
}

if (!class_exists('StockMvt')) {
    class StockMvt
    {
        public ?int $id = null;
        public string $date_add = '';
        public int $id_employee = 0;
        public string $employee_firstname = '';
        public string $employee_lastname = '';
        public int $id_stock = 0;
        public int $physical_quantity = 0;
        public int $id_stock_mvt_reason = 0;
        public int $sign = 1;
        public float $price_te = 0.0;

        public function add(): bool
        {
            $this->id = 1;

            return true;
        }
    }
}

// --- admin-ui ---
if (!defined('_DB_PREFIX_')) {
    define('_DB_PREFIX_', 'ps_');
}

if (!function_exists('pSQL')) {
    function pSQL(string $string, bool $htmlOK = false): string
    {
        return addslashes($string);
    }
}

if (!function_exists('bqSQL')) {
    function bqSQL(string $string): string
    {
        return str_replace('`', '\\`', $string);
    }
}

if (!class_exists('Db')) {
    /**
     * Records the queries; answers with the values the test sets.
     */
    class Db
    {
        public const INSERT = 1;
        public const INSERT_IGNORE = 2;
        public const REPLACE = 3;

        /** @var list<string> */
        public array $queries = [];
        public mixed $value = 0;
        /** @var list<array<string, mixed>> */
        public array $rows = [];
        /** What getInstance() returns: set by the test (upgrade scripts). */
        public static ?Db $instance = null;

        public static function getInstance(bool $master = true): self
        {
            return self::$instance ??= new self();
        }

        public function getValue(string $sql, bool $useCache = true): mixed
        {
            $this->queries[] = $sql;

            return $this->value;
        }

        /** What getRow() returns (false: no row). */
        public mixed $row = false;

        public function getRow(string $sql, bool $useCache = true): mixed
        {
            $this->queries[] = $sql;

            return $this->row;
        }

        /**
         * @return list<array<string, mixed>>
         */
        public function executeS(string $sql, bool $array = true, bool $useCache = true): array
        {
            $this->queries[] = $sql;

            return $this->rows;
        }

        public function getMsgError(): string
        {
            return '';
        }

        /** What getNumberError() returns (0: the last query worked). */
        public int $errorNumber = 0;

        /** Writes that fail: execute() and delete() return false when their SQL starts with it. */
        public ?string $failOn = null;

        /** Makes them throw instead, as PrestaShop does in debug mode. */
        public bool $throwOnFailure = false;

        private function succeeds(string $sql): bool
        {
            if (null === $this->failOn || !str_starts_with($sql, $this->failOn)) {
                return true;
            }
            if ($this->throwOnFailure) {
                throw new \RuntimeException('SQL error: ' . $sql);
            }

            return false;
        }

        public function getNumberError(): int
        {
            return $this->errorNumber;
        }

        public function execute(string $sql, bool $useCache = true): bool
        {
            $this->queries[] = $sql;

            return $this->succeeds($sql);
        }

        /**
         * @param array<mixed> $data
         */
        /** @var list<array{table: string, data: array<mixed>}> */
        public array $inserted = [];

        public function Insert_ID(): int
        {
            return 1;
        }

        /** What Affected_Rows() returns: rows touched by the last write. */
        public int $affectedRows = 1;

        public function Affected_Rows(): int
        {
            return $this->affectedRows;
        }

        public function insert(string $table, array $data, bool $nullValues = false, bool $useCache = true, int $type = 1, bool $addPrefix = true): bool
        {
            $this->queries[] = 'INSERT ' . $table;
            $this->inserted[] = ['table' => $table, 'data' => $data];

            return true;
        }

        public function delete(string $table, string $where = '', int $limit = 0, bool $useCache = true, bool $addPrefix = true): bool
        {
            $this->queries[] = 'DELETE ' . $table . ' WHERE ' . $where;

            return $this->succeeds('DELETE ' . $table . ' WHERE ' . $where);
        }

        /**
         * @param array<mixed> $data
         */
        public function update(string $table, array $data, string $where = '', int $limit = 0, bool $nullValues = false, bool $useCache = true, bool $addPrefix = true): bool
        {
            $this->queries[] = 'UPDATE ' . $table . ' ' . json_encode($data) . ' WHERE ' . $where;

            return true;
        }
    }
}

// --- images ---

if (!class_exists('ImageType')) {
    class ImageType
    {
        public string $name = '';
        public int $width = 0;
        public int $height = 0;
    }
}

if (!class_exists('ImageManager')) {
    /**
     * Records the thumbnails asked for; answers with $result.
     */
    class ImageManager
    {
        /** @var list<array{target: string, width: int, height: int, format: string, force: bool}> */
        public static array $resized = [];
        public static bool $result = true;

        public static function resize(string $source, string $target, ?int $width = null, ?int $height = null, string $format = 'jpg', bool $force = false, mixed ...$rest): bool
        {
            self::$resized[] = ['target' => $target, 'width' => (int) $width, 'height' => (int) $height, 'format' => $format, 'force' => $force];

            return self::$result;
        }
    }
}

// --- features ---

if (!class_exists('FeatureValue')) {
    /** As PrestaShop 8: no position on feature values. */
    class FeatureValue
    {
        public int $id_feature = 0;
        public bool $custom = false;
    }
}
