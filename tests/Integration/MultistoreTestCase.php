<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

use Mintfull\MintyMcpServer\Tests\Integration\Support\McpClient;

/**
 * Base of the tests that call the other shops of the multistore set up by setup-multistore.php.
 * run.sh runs them after the other tests, once the shop is a multistore.
 *
 * Environment, set by multistore.sh: MCP_MULTISTORE, the JSON line of setup-multistore.php, and
 * MCP_MULTISTORE_TARGET (optional), the host:port the requests to the shops are sent to.
 */
abstract class MultistoreTestCase extends IntegrationTestCase
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $shops = null;

    /** @var array<string, McpClient> */
    private static array $clients = [];

    protected function setUp(): void
    {
        if (false === getenv('MCP_MULTISTORE') || '' === getenv('MCP_MULTISTORE')) {
            self::markTestSkipped('MCP_MULTISTORE is not set: multistore.sh sets it after setup-multistore.php.');
        }
    }

    /**
     * A shop of setup-multistore.php: "second" or "shared".
     *
     * @return array{id_shop: int, domain: string, id_customer: int, id_address: int, key: string, id_shop_group?: int, other_shop?: int}
     */
    protected static function shop(string $name): array
    {
        self::$shops ??= json_decode(self::env('MCP_MULTISTORE'), true, 512, JSON_THROW_ON_ERROR);
        $shop = self::$shops[$name] ?? null;
        if (!is_array($shop)) {
            throw new \RuntimeException(sprintf('MCP_MULTISTORE has no "%s" shop.', $name));
        }

        $typed = [
            'id_shop' => (int) $shop['id_shop'],
            'domain' => (string) $shop['domain'],
            'id_customer' => (int) $shop['id_customer'],
            'id_address' => (int) $shop['id_address'],
            'key' => (string) $shop['key'],
        ];
        foreach (['id_shop_group', 'other_shop'] as $key) {
            if (isset($shop[$key])) {
                $typed[$key] = (int) $shop[$key];
            }
        }

        return $typed;
    }

    /**
     * The MCP client of a shop of setup-multistore.php, with its token or another one.
     */
    protected static function clientOf(string $name, ?string $key = null): McpClient
    {
        $shop = self::shop($name);
        $key ??= $shop['key'];
        $target = getenv('MCP_MULTISTORE_TARGET');

        return self::$clients[$name . ':' . $key] ??= new McpClient(
            'http://' . $shop['domain'],
            $key,
            false === $target || '' === $target ? null : $shop['domain'] . ':' . $target
        );
    }
}
