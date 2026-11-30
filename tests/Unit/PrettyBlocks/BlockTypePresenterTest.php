<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\PrettyBlocks\BlockTypePresenter;
use PHPUnit\Framework\TestCase;

class BlockTypePresenterTest extends TestCase
{
    public function testDetail_FullDefinition_DescribesFieldsAndItems(): void
    {
        $detail = (new BlockTypePresenter())->detail([
            'name' => 'Selections',
            'description' => 'Category slider',
            'code' => 'minty_selections',
            'tab' => 'general',
            'templates' => ['default' => 'module:x/default.tpl'],
            'config' => ['fields' => [
                'section' => ['type' => 'heading', 'label' => 'Head'],
                'title_size' => ['type' => 'select', 'label' => 'Size', 'choices' => ['xl' => 'Large']],
            ]],
            'repeater' => ['name' => 'Selections', 'groups' => [
                'category' => ['type' => 'selector', 'label' => 'Category', 'collection' => 'Category'],
                'video_url' => ['type' => 'text', 'label' => 'Video', 'legend' => 'OVH link'],
            ]],
        ]);

        self::assertSame('minty_selections', $detail['type']);
        self::assertTrue($detail['has_items']);
        self::assertSame(['default'], $detail['templates']);
        self::assertSame(
            ['title_size' => ['type' => 'select', 'label' => 'Size', 'choices' => ['xl' => 'Large']]],
            $detail['fields']
        );
        self::assertSame([
            'category' => ['type' => 'selector', 'label' => 'Category', 'links_to' => 'Category'],
            'video_url' => ['type' => 'text', 'label' => 'Video', 'help' => 'OVH link'],
        ], $detail['item_fields']);
    }

    public function testSummary_BlockWithoutRepeater_HasNoItems(): void
    {
        $summary = (new BlockTypePresenter())->summary(['code' => 'minty_banner', 'name' => 'Banner']);

        self::assertSame(
            ['type' => 'minty_banner', 'name' => 'Banner', 'description' => '', 'tab' => 'general', 'has_items' => false],
            $summary
        );
    }
}
