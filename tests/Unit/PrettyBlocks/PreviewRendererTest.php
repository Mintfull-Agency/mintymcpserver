<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\PrettyBlocks\PreviewRenderer;
use PHPUnit\Framework\TestCase;

final class PreviewRendererTest extends TestCase
{
    public function testWithoutAjax_BlockLoadedInAjax_IsRenderedInThePage(): void
    {
        $block = ['instance_id' => 'a', 'settings' => ['title' => 'Hero', 'default' => ['load_ajax' => true, 'container' => true]]];

        self::assertSame(
            ['instance_id' => 'a', 'settings' => ['title' => 'Hero', 'default' => ['load_ajax' => false, 'container' => true]]],
            PreviewRenderer::withoutAjax($block)
        );
        self::assertSame(['settings' => []], PreviewRenderer::withoutAjax(['settings' => []]));
    }
}
