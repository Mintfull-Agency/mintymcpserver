<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

use Mintfull\MintyMcpServer\Tests\Integration\Support\McpClient;

/**
 * Smoke test of the MCP endpoint, also run on the PrestaShop 1.7.8 build (build/prestashop-1.7.8/ci/smoke.sh).
 *
 * A call that does not answer JSON-RPC, or a tool that reports an internal error (an exception
 * inside PrestaShop or the module), fails. Refusals of the generated arguments ("does not exist",
 * "nothing to update"...) are expected and pass. Needs no database access.
 */
final class SmokeTest extends IntegrationTestCase
{
    public function testToolsList_ThisPrestaShop_ListsTheToolsOfTheCatalog(): void
    {
        self::assertCount(self::expectedToolCount(), self::toolNames(), 'tools listed by tools/list');
    }

    public function testReadTools_GeneratedArguments_AnswerWithoutInternalError(): void
    {
        $failures = [];
        $calls = 0;
        foreach ((array) self::rpc('tools/list', [])['tools'] as $tool) {
            if (empty($tool['annotations']['readOnlyHint'])) {
                continue;
            }
            ++$calls;
            $failure = self::callFailure((string) $tool['name'], self::sampleArgs((array) ($tool['inputSchema'] ?? [])));
            if (null !== $failure) {
                $failures[] = $failure;
            }
        }

        self::assertGreaterThan(0, $calls, 'read tools called');
        self::assertSame([], $failures, 'read tools that crashed');
    }

    /**
     * GD: an image is a resource on PHP 7, an object on PHP 8; a failed decode only drops the preview.
     */
    public function testProductImages_Previews_ReturnTheImagesOfTheProduct(): void
    {
        $result = self::rpc('tools/call', ['name' => 'catalog_get_product_images', 'arguments' => ['product_ids' => [6], 'previews' => true]]);
        $types = array_map(static fn (array $block): string => (string) ($block['type'] ?? ''), (array) ($result['content'] ?? []));

        self::assertContains('image', $types, 'preview of the photos of product 6');
    }

    /**
     * Writes that go through the core order commands and differ between PrestaShop versions,
     * without checking their effect: the other tests of this folder check what most of them do in the
     * database, not cancel_products, real payments and discounts, feature and attribute values.
     */
    public function testVersionDependentWrites_DemoData_AnswerWithoutError(): void
    {
        $failures = [];
        $order = self::write($failures, 'order_create', self::orderArgs([6 => 2], 10) + ['id_address_invoice' => self::ADDRESS]);
        $idOrder = $order['id_order'] ?? null;
        if (null !== $idOrder) {
            $lines = self::write($failures, 'order_get', ['id_order' => $idOrder])['lines'] ?? [];
            $idDetail = $lines[0]['id_order_detail'] ?? null;
            if (self::orderLinesEditable()) {
                self::write($failures, 'order_add_product', ['id_order' => $idOrder, 'id_product' => 8, 'quantity' => 1, 'unit_price_tax_incl' => 11.9]);
            }
            self::write($failures, 'order_add_payment', ['id_order' => $idOrder, 'amount' => 1.5, 'payment_method' => 'Bank wire']);
            self::write($failures, 'order_add_discount', ['id_order' => $idOrder, 'name' => 'ci', 'type' => 'percent', 'value' => '10']);
            self::write($failures, 'order_update', ['id_order' => $idOrder, 'tracking_number' => 'CI1', 'internal_note' => 'ci']);
            if (null !== $idDetail) {
                self::write($failures, 'order_cancel_products', ['id_order' => $idOrder, 'lines' => [['id_order_detail' => $idDetail, 'quantity' => 1]], 'dry_run' => false]);
                self::write($failures, 'order_refund_partial', ['id_order' => $idOrder, 'lines' => [['id_order_detail' => $idDetail, 'quantity' => 1, 'amount' => 1]], 'dry_run' => true]);
            }
        }
        // On a single shop, as most shops are, without all_shops. On a kept shop that the multistore
        // tests turned into a multistore, writing to a feature or attribute group of every shop needs it.
        $allShops = self::countRows('ps_shop') > 1 ? ['all_shops' => true] : [];
        self::write($failures, 'feature_value_create', ['feature_id' => 1, 'value' => 'ci'] + $allShops);
        self::write($failures, 'attribute_value_create', ['attribute_group_id' => 1, 'name' => 'ci'] + $allShops);

        self::assertSame([], $failures, 'writes that failed');
    }

    /**
     * Tools of docs/tool-catalog.json, except PrettyBlocks (not installed on the test shop), the
     * compact-mode ones (listed instead of the others only when compact mode is on) and the order
     * line tools where the core cannot edit lines outside the back office.
     */
    private static function expectedToolCount(): int
    {
        $catalog = json_decode((string) file_get_contents(__DIR__ . '/../../docs/tool-catalog.json'), true, 512, JSON_THROW_ON_ERROR);
        $skipped = self::orderLinesEditable() ? [] : ['order_add_product', 'order_update_product', 'order_delete_product'];
        $count = 0;
        foreach ($catalog['tools'] as $name => $tool) {
            if (!in_array($tool['group'], ['prettyblocks', 'compact'], true) && !in_array($name, $skipped, true)) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Why a call failed (no answer, JSON-RPC error, internal error), or null.
     *
     * @param array<string, mixed> $args
     */
    private static function callFailure(string $name, array $args): ?string
    {
        try {
            $data = self::client()->post('tools/call', ['name' => $name, 'arguments' => McpClient::object($args)]);
        } catch (\RuntimeException $e) {
            return sprintf('%s %s: %s', $name, substr(self::json($args), 0, 120), $e->getMessage());
        }
        if (isset($data['error'])) {
            return sprintf('%s %s: JSON-RPC error %s', $name, substr(self::json($args), 0, 120), self::json($data['error']));
        }
        $result = (array) ($data['result'] ?? []);
        $text = McpClient::text($result);
        if (!empty($result['isError']) && McpClient::isInternal($result, $text)) {
            return sprintf('%s: %s', $name, substr($text, 0, 300));
        }

        return null;
    }

    /**
     * Calls a write that must succeed, records its failure; returns its answer.
     *
     * @param list<string> $failures
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private static function write(array &$failures, string $name, array $args): array
    {
        try {
            $data = self::call($name, $args);
        } catch (\RuntimeException $e) {
            $failures[] = sprintf('%s: %s', $name, $e->getMessage());

            return [];
        }
        $result = (array) ($data['result'] ?? []);
        if (isset($data['error']) || !empty($result['isError'])) {
            $failures[] = sprintf('%s: %s', $name, substr(isset($data['error']) ? self::json($data['error']) : McpClient::text($result), 0, 300));

            return [];
        }
        $structured = $result['structuredContent'] ?? null;
        if (is_array($structured)) {
            return $structured;
        }
        $decoded = json_decode((string) ($result['content'][0]['text'] ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The required arguments of a tool, with a value of their type.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private static function sampleArgs(array $schema): array
    {
        $args = [];
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            if (in_array($name, (array) ($schema['required'] ?? []), true)) {
                $args[$name] = self::sample((string) $name, (array) $property);
            }
        }

        return $args;
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function sample(string $name, array $schema): mixed
    {
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $type = array_values(array_filter($type, static fn ($t): bool => 'null' !== $t))[0] ?? null;
        }
        if (isset($schema['enum'])) {
            return $schema['enum'][0];
        }
        if (array_key_exists('default', $schema)) {
            return $schema['default'];
        }

        return match ($type) {
            'integer' => max(1, (int) ($schema['minimum'] ?? 1)),
            'number' => 1,
            'boolean' => 'dry_run' === $name,
            'array' => ($schema['minItems'] ?? 0) > 0 ? [self::sample($name, (array) ($schema['items'] ?? []))] : [],
            'object' => McpClient::object(self::sampleArgs($schema)),
            default => str_contains($name, 'url') ? 'http://localhost/' : 'test',
        };
    }
}
