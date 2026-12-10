<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;

/**
 * Written for the MCP PHP SDK, which validates the arguments against the schema before the call.
 */
final class OrderTools
{
    /**
     * @param list<int> $ids Order IDs.
     * @param array<int, string> $tags Free tags.
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'orders_sorted')]
    public function sorted(
        #[Schema(enum: ['ASC', 'DESC'])] string $dir = 'ASC',
        #[Schema(minimum: 1, maximum: 100)] int $limit = 10,
        #[Schema(pattern: '^[A-Z]{9}$')] ?string $reference = null,
        #[Schema(maxItems: 3, uniqueItems: true)] array $ids = [],
        array $tags = [],
        array $extra = [],
    ): array {
        return ['dir' => $dir, 'limit' => $limit, 'reference' => $reference, 'ids' => $ids, 'tags' => $tags];
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(name: 'orders_lookup')]
    public function lookup(int|string $idOrReference): array
    {
        return ['type' => get_debug_type($idOrReference)];
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(name: 'orders_flag')]
    public function flag(Priority $level, ?string $note): array
    {
        return ['level' => $level->name, 'note' => $note];
    }

    #[McpTool(name: 'orders_create')]
    public function create(): object
    {
        $order = new class () {
            public int $id = 12;
            public string $reference = 'XKBKNABJK';
            protected string $secret = 'hidden';
        };

        return $order;
    }

    #[McpTool(name: 'orders_refused')]
    public function refused(): FakeCallToolResult
    {
        return new FakeCallToolResult([(object) ['type' => 'text', 'text' => 'Order 7 is already shipped.']], true);
    }

    /**
     * Same shape as update_customer_by_id in ps_mcp_tools: the allowed fields are an allow-list.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'orders_customer_update')]
    #[Schema(properties: ['data' => ['type' => 'object', 'properties' => ['firstname' => ['type' => 'string'], 'email' => ['type' => 'string']], 'additionalProperties' => false]])]
    public function customerUpdate(int $id, array $data): array
    {
        return ['id' => $id, 'data' => $data];
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'orders_options')]
    #[Schema(properties: ['options' => ['type' => 'object', 'additionalProperties' => false]])]
    public function options(array $options = [], #[Schema(pattern: '^a\\\\/b$')] ?string $path = null): array
    {
        return ['options' => $options, 'path' => $path];
    }

    /**
     * @param array{
     *     firstname: string,
     *     address: array{city: string},
     * } $customer
     * @param ?array{note: string} $extra
     *
     * @return array<string, mixed>
     */
    #[McpTool(name: 'orders_shape')]
    public function shape(array $customer, ?array $extra): array
    {
        return ['customer' => $customer, 'extra' => $extra];
    }

    #[McpTool(name: 'orders_structured')]
    public function structured(): FakeCallToolResult
    {
        return new FakeCallToolResult([(object) ['type' => 'text', 'text' => '{"id":7}']], false, ['id' => 7]);
    }
}
