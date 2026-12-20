<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;

/**
 * The tools announced as reaching outside the shop (MCP openWorldHint), as the tool catalog of
 * docs/index.html lists them (bin/build-tool-catalog.py reads the openWorld of each definition).
 * A tool that starts downloading a file from an address given by the caller must be added here
 * and declare openWorld: true, so that a client can ask the user before the call.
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
        // Compact mode: they run any write tool, the ones above included.
        'shop_run_write_batch',
        'shop_run_write_tool',
    ];

    public function testCatalog_OpenWorldTools_AreExactlyTheOnesThatDownloadFromAnotherSite(): void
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
}
