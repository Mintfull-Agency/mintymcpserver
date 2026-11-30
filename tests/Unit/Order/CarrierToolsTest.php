<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\CarrierLister;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\CarrierTools;

final class CarrierToolsTest extends OrderTestCase
{
    public function testCarriersList_ActiveFilter_IsPassedToTheListerUnderCarriersRead(): void
    {
        $lister = $this->createMock(CarrierLister::class);
        $lister->expects(self::once())->method('list')->with(1, 1, false)->willReturn([]);
        $languages = $this->createMock(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $tool = self::tool(new CarrierTools($lister, $languages), 'carriers_list');

        self::assertSame([Capability::CARRIERS_READ, true], [$tool->capability, $tool->readOnly]);
        ($tool->handler)(new Args(['active' => false]), self::context());
    }
}
