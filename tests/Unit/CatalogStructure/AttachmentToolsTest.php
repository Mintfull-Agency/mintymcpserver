<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\AttachmentRepository;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Tool\AttachmentTools;

final class AttachmentToolsTest extends CatalogStructureTestCase
{
    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $tools = new AttachmentTools($this->createStub(AttachmentRepository::class), $this->languages());

        $this->assertToolContracts($tools, ['attachments_list' => [Capability::ATTACHMENTS_READ, true, false, true]]);
    }

    public function testListAttachments_AddsTheProductsOfEachFile(): void
    {
        $attachments = $this->createMock(AttachmentRepository::class);
        $attachments->expects(self::once())->method('attachments')->with(1, 1, 'notice', 8, 50, 0)->willReturn([
            ['id_attachment' => 2, 'name' => 'Notice', 'description' => '', 'file_name' => 'notice.pdf', 'mime' => 'application/pdf', 'file_size' => 1024, 'products_count' => 1],
            ['id_attachment' => 3, 'name' => 'Garantie', 'description' => '', 'file_name' => 'g.pdf', 'mime' => 'application/pdf', 'file_size' => 2048, 'products_count' => 0],
        ]);
        $attachments->method('products')->with([2, 3], 1, 1, 20)->willReturn([2 => [['id_product' => 8, 'name' => 'Tente']]]);
        $attachments->method('attachmentsCount')->willReturn(2);

        $result = $this->call(new AttachmentTools($attachments, $this->languages()), 'attachments_list', ['query' => 'notice', 'product_id' => 8]);

        self::assertSame([['id_product' => 8, 'name' => 'Tente']], $result['attachments'][0]['products']);
        self::assertSame([], $result['attachments'][1]['products']);
        self::assertSame(2, $result['total']);
    }

    public function testListAttachments_ProductIdZero_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);

        $this->call(new AttachmentTools($this->createStub(AttachmentRepository::class), $this->languages()), 'attachments_list', ['product_id' => 0]);
    }
}
