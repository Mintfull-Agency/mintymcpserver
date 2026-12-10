<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures;

use Mintfull\MintyMcpServer\Security\AuthContext;
use PrestaShop\Module\PsMcpServer\Server\Attributes\PsMcpSchema;
use PrestaShop\Module\PsMcpServer\Server\Attributes\PsMcpTool;
use PrestaShop\Module\PsMcpServer\Server\Attributes\PsMcpToolAnnotations;

/**
 * Written for ps_mcp_server, which is not installed in the tests: its attribute classes do not exist.
 */
final class BlockTools
{
    /**
     * @return array<string, mixed>
     */
    #[PsMcpTool(
        name: 'blocks_list',
        title: 'Blocks',
        description: 'List the blocks.',
        annotations: new PsMcpToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
        meta: ['category' => 'content']
    )]
    #[PsMcpSchema(properties: ['status' => ['type' => 'string', 'enum' => ['all', 'live']]])]
    public function blocksList(string $status = 'all', int $page = 1): array
    {
        return ['status' => $status, 'page' => $page];
    }

    /**
     * Deletes one block.
     *
     * @param int $id Block ID.
     *
     * @return array<string, mixed>
     */
    #[PsMcpTool(name: 'block_delete', annotations: new PsMcpToolAnnotations(readOnlyHint: false, destructiveHint: true))]
    public function blockDelete(int $id, bool $force = false): array
    {
        if (404 === $id) {
            throw new FakeToolCallException('Block 404 does not exist.');
        }
        if (500 === $id) {
            throw new \RuntimeException('Database down');
        }

        return ['deleted' => $id, 'force' => $force];
    }

    #[PsMcpTool(name: 'blocks_shop', meta: ['minty/right' => 'stats.read'], annotations: new PsMcpToolAnnotations(readOnlyHint: true))]
    public static function shop(AuthContext $context): int
    {
        return $context->idShop;
    }

    /**
     * @return list<string>
     */
    #[PsMcpTool(name: 'blocks_hooks', annotations: new PsMcpToolAnnotations(readOnlyHint: true))]
    public function hooks(): array
    {
        return ['displayHome', 'displayFooter'];
    }

    public function notATool(): void
    {
    }
}
