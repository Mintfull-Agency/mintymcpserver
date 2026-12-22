<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;

/**
 * The tools announced as reaching outside the shop (MCP openWorldHint), as the tool catalog of
 * docs/index.html lists them (bin/build-tool-catalog.py reads the openWorld of each definition).
 * A tool that starts downloading a file from an address given by the caller, or e-mailing a
 * customer, must be added here and declare openWorld: true, so that a client can ask the user
 * before the call.
 */
final class OpenWorldToolsTest extends TestCase
{
    private const OPEN_WORLD = [
        // texture_url: the texture image is downloaded onto the shop.
        'attribute_value_create',
        'attribute_value_update',
        // logo_url: the logo is downloaded onto the shop.
        'manufacturer_create',
        'manufacturer_update',
        'supplier_create',
        'supplier_update',
        // Remote files of the block fields are copied onto the shop (MediaImporter).
        'pb_add_block',
        'pb_add_item',
        'pb_update_block',
        // The customer gets an e-mail: the message itself, the status of the order or of the return...
        'customer_message_send',
        'customer_thread_reply',
        'merchandise_return_set_status',
        'order_cancel',
        'order_cancel_products',
        'order_create',
        'order_resend_status_email',
        'order_update',
        // ... or the "credit_slip" e-mail PrestaShop sends with each refund.
        'order_refund_partial',
        'order_refund_standard',
        'order_return_products',
        // Compact mode: they run any write tool, the ones above included.
        'shop_run_write_batch',
        'shop_run_write_tool',
    ];

    public function testCatalog_OpenWorldTools_AreExactlyTheOnesThatReachOutsideTheShop(): void
    {
        $html = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/index.html');
        self::assertSame(1, preg_match('#<script type="application/json" id="mcp-tool-catalog">(.*?)</script>#s', $html, $match));
        /** @var array{tools: list<array{name: string, open_world: bool}>} $catalog */
        $catalog = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);

        $openWorld = array_column(array_filter($catalog['tools'], static fn (array $tool): bool => $tool['open_world']), 'name');
        $expected = self::OPEN_WORLD;
        sort($openWorld);
        sort($expected);

        self::assertSame($expected, $openWorld);
    }

    public function testToolProviders_DownloadingRemoteFiles_DeclareAnOpenWorldTool(): void
    {
        $downloading = [];
        foreach (glob(dirname(__DIR__, 3) . '/classes/Tool/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (1 !== preg_match('/\b(MediaImporter|RemoteImage)\b/', $source)) {
                continue;
            }
            $downloading[] = basename($file);
            self::assertStringContainsString('openWorld: true', $source, basename($file) . ' downloads remote files: its tools that do so must declare openWorld: true.');
        }

        self::assertNotSame([], $downloading);
    }
}
