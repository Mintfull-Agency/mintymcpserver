<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

use Mintfull\MintyMcpServer\Tests\Integration\Support\McpClient;
use Mintfull\MintyMcpServer\Tests\Integration\Support\ShopDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Base of the tests that call the MCP endpoint of a real shop (tests/Integration/run.sh).
 *
 * The IDs are those of the demo data of a standard install (customer 2 and its address 2, the
 * mugs 6, 7 and 8 without combinations, taxed at 20% with PS_COUNTRY=fr, carrier 2, order states
 * 2 "Payment accepted" and 5 "Delivered"): another shop needs its own.
 *
 * Environment, set by run.sh: MCP_BASE_URL, MCP_KEY, MCP_CONNECT_TO (optional), MCP_DB_HOST (the
 * MariaDB container, for the tests that read the database) and ORDER_LINES_EDITABLE (0 or 1, from
 * the PrestaShop version: the tests do not take it from the module, which could hide the order
 * line tools by mistake).
 */
abstract class IntegrationTestCase extends TestCase
{
    protected const CUSTOMER = 2;
    protected const ADDRESS = 2;
    protected const CARRIER = 2;
    protected const PAID = 2;
    protected const DELIVERED = 5;

    /** Tables that hold rows of a product, deleted with it. */
    protected const PRODUCT_TABLES = [
        'product', 'product_shop', 'product_lang', 'product_attribute', 'product_attribute_shop', 'image', 'image_shop', 'specific_price',
        'category_product', 'feature_product', 'stock_available', 'product_supplier', 'product_carrier', 'product_download',
    ];

    private static ?McpClient $client = null;
    private static ?ShopDatabase $database = null;

    protected static function env(string $name): string
    {
        $value = getenv($name);
        if (false === $value || '' === $value) {
            throw new \RuntimeException(sprintf('%s is required: run the tests with tests/Integration/run.sh.', $name));
        }

        return $value;
    }

    protected static function orderLinesEditable(): bool
    {
        $value = self::env('ORDER_LINES_EDITABLE');
        if (!in_array($value, ['0', '1'], true)) {
            throw new \RuntimeException('ORDER_LINES_EDITABLE must be 0 or 1.');
        }

        return '1' === $value;
    }

    protected static function client(): McpClient
    {
        $connectTo = getenv('MCP_CONNECT_TO');

        return self::$client ??= new McpClient(
            self::env('MCP_BASE_URL'),
            self::env('MCP_KEY'),
            false === $connectTo || '' === $connectTo ? null : $connectTo
        );
    }

    /**
     * The result of a JSON-RPC call; fails on a JSON-RPC error or an answer that is not JSON.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    protected static function rpc(string $method, array $params): array
    {
        try {
            $data = self::client()->post($method, $params);
        } catch (\RuntimeException $e) {
            self::fail(sprintf('%s %s: %s', $method, substr(self::json($params), 0, 120), $e->getMessage()));
        }
        if (isset($data['error'])) {
            self::fail(sprintf('%s %s: JSON-RPC error %s', $method, substr(self::json($params), 0, 120), self::json($data['error'])));
        }

        return (array) ($data['result'] ?? []);
    }

    /**
     * Calls a tool that must succeed; returns its structured answer.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    protected static function tool(string $name, array $args): array
    {
        $result = self::rpc('tools/call', ['name' => $name, 'arguments' => McpClient::object($args)]);
        if (!empty($result['isError'])) {
            self::fail(sprintf('%s %s: error: %s', $name, self::json($args), substr(McpClient::text($result), 0, 400)));
        }
        $structured = $result['structuredContent'] ?? null;

        return is_array($structured) ? $structured : [];
    }

    /**
     * Calls a tool that must refuse the call, not crash; returns the text of the refusal.
     *
     * @param array<string, mixed> $args
     */
    protected static function toolRefusal(string $name, array $args): string
    {
        $result = self::rpc('tools/call', ['name' => $name, 'arguments' => McpClient::object($args)]);
        $text = McpClient::text($result);
        if (empty($result['isError'])) {
            self::fail(sprintf('%s %s: no error: %s', $name, self::json($args), substr($text, 0, 400)));
        }
        if (McpClient::isInternal($result, $text)) {
            self::fail(sprintf('%s %s: crashed instead of refusing: %s', $name, self::json($args), substr($text, 0, 400)));
        }

        return $text;
    }

    /**
     * @return list<string>
     */
    protected static function toolNames(): array
    {
        return array_map(static fn (array $tool): string => (string) $tool['name'], (array) self::rpc('tools/list', [])['tools']);
    }

    /**
     * @param array<int|string, scalar> $params
     *
     * @return list<array<string, string|null>>
     */
    protected static function rows(string $sql, array $params = []): array
    {
        return (self::$database ??= new ShopDatabase(self::env('MCP_DB_HOST')))->rows($sql, $params);
    }

    /**
     * The only row of a query; fails when there is none or more than one.
     *
     * @param array<int|string, scalar> $params
     *
     * @return array<string, string|null>
     */
    protected static function one(string $sql, array $params = []): array
    {
        $rows = self::rows($sql, $params);
        if (1 !== count($rows)) {
            self::fail(sprintf('%d rows for: %s', count($rows), $sql));
        }

        return $rows[0];
    }

    /**
     * @param string $from what follows FROM: a table and its WHERE clause
     * @param array<int|string, scalar> $params
     */
    protected static function countRows(string $from, array $params = []): int
    {
        return (int) self::one('SELECT COUNT(*) AS n FROM ' . $from, $params)['n'];
    }

    /**
     * Rows of a product in each of PRODUCT_TABLES.
     *
     * @return array<string, int>
     */
    protected static function productRows(int $idProduct): array
    {
        $counts = [];
        foreach (self::PRODUCT_TABLES as $table) {
            $counts[$table] = self::countRows('ps_' . $table . ' WHERE id_product = ?', [$idProduct]);
        }

        return $counts;
    }

    protected static function num(mixed $value): float
    {
        return round((float) $value, 2);
    }

    protected static function stock(int $idProduct): int
    {
        return (int) self::one(
            'SELECT quantity FROM ps_stock_available WHERE id_product = ? AND id_product_attribute = 0',
            [$idProduct]
        )['quantity'];
    }

    /**
     * Puts the available stock of a product back to a level, so that a kept shop can run the tests again.
     */
    protected static function stockLevel(int $idProduct, int $quantity): void
    {
        if (self::stock($idProduct) !== $quantity) {
            self::tool('stock_set_quantity', ['product_id' => $idProduct, 'quantity' => $quantity, 'dry_run' => false]);
        }
    }

    /**
     * The orders of the tests use up the mugs: back to a known level first.
     */
    protected static function resetMugStock(): void
    {
        self::stockLevel(6, 300);
        self::stockLevel(7, 300);
    }

    /**
     * Arguments of an order of the demo customer.
     *
     * @param array<int, int> $lines quantity by product ID
     *
     * @return array<string, mixed>
     */
    protected static function orderArgs(array $lines, int $state = self::PAID): array
    {
        $products = [];
        foreach ($lines as $idProduct => $quantity) {
            $products[] = ['id_product' => $idProduct, 'quantity' => $quantity];
        }

        return [
            'id_customer' => self::CUSTOMER,
            'products' => $products,
            'payment_module' => 'ps_wirepayment',
            'id_order_state' => $state,
            'id_address_delivery' => self::ADDRESS,
            'id_carrier' => self::CARRIER,
        ];
    }

    /**
     * @param array<int, int> $lines quantity by product ID
     */
    protected static function newOrder(array $lines, int $state = self::PAID): int
    {
        return (int) self::tool('order_create', self::orderArgs($lines, $state))['id_order'];
    }

    /**
     * @return array<string, string|null>
     */
    protected static function order(int $idOrder): array
    {
        return self::one('SELECT * FROM ps_orders WHERE id_order = ?', [$idOrder]);
    }

    /**
     * @return array<string, string|null>
     */
    protected static function detail(int $idOrder, int $idProduct): array
    {
        return self::one('SELECT * FROM ps_order_detail WHERE id_order = ? AND product_id = ?', [$idOrder, $idProduct]);
    }

    /**
     * What the totals of an order add up to, tax included.
     *
     * @param array<string, string|null> $order
     */
    protected static function paidTotal(array $order): float
    {
        return self::num((float) $order['total_products_wt'] + (float) $order['total_shipping_tax_incl']
            + (float) $order['total_wrapping_tax_incl'] - (float) $order['total_discounts_tax_incl']);
    }

    protected static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
