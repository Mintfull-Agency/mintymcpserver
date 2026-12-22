<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ObjectRights;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Mcp/Fixtures/modules/mymodule/MyModuleReport.php';
require_once __DIR__ . '/../Mcp/Fixtures/modules/mymodule/MyModuleSubclasses.php';

final class ObjectRightsTest extends TestCase
{
    public function testIsNeverRemoved_CustomerAccount_ByNameOrByInheritance(): void
    {
        self::assertTrue(ObjectRights::isNeverRemoved('Customer'));
        self::assertTrue(ObjectRights::isNeverRemoved('MyModule\\Customer'));
        // An undo would otherwise delete the account through the subclass (ChangeReverter).
        self::assertTrue(ObjectRights::isNeverRemoved('MyModuleCustomer'));
        self::assertTrue(ObjectRights::isCovered('MyModuleCustomer'));
    }

    public function testIsNeverRemoved_OtherClasses_AreNot(): void
    {
        self::assertFalse(ObjectRights::isNeverRemoved('MyModuleReport'));
        self::assertFalse(ObjectRights::isNeverRemoved('MyModuleShopProduct'));
        self::assertFalse(ObjectRights::isNeverRemoved('MyModuleMissing'));
    }
}
