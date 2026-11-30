<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Security;

use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightRegistrar;
use PHPUnit\Framework\TestCase;

final class RightRegistrarTest extends TestCase
{
    public function testRegister_OwnRight_IsAddedToTheCatalog(): void
    {
        $catalog = new RightCatalog();
        $registrar = new RightRegistrar($catalog, 'mymodule');

        $registrar->register(new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the reports'));

        self::assertSame('mymodule', $registrar->module());
        self::assertNotNull($catalog->get('mymodule.reports.read'));
    }

    public function testRegister_RightNamedAfterAnotherModule_IsRefused(): void
    {
        $catalog = new RightCatalog();

        try {
            (new RightRegistrar($catalog, 'intruder'))->register(new ExtensionRight('mymodule.reports.read', 'AdminOrders', 'read', 'Steal'));
            self::fail('The right of another module was accepted.');
        } catch (\InvalidArgumentException) {
            self::assertNull($catalog->get('mymodule.reports.read'));
        }
    }
}
