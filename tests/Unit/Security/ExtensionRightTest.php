<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Security;

use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExtensionRightTest extends TestCase
{
    public function testConstruct_ValidRight_ExposesItsContract(): void
    {
        $right = new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the sales reports', 'My module');

        self::assertInstanceOf(RightInterface::class, $right);
        self::assertSame('mymodule.reports.read', $right->id());
        self::assertSame('mymodule.reports.read', $right->value);
        self::assertSame('mymodule', $right->module());
        self::assertSame('AdminMyModuleReports', $right->tabClassName());
        self::assertSame('read', $right->permission());
        self::assertSame('ROLE_MOD_TAB_ADMINMYMODULEREPORTS_READ', $right->psRole());
        self::assertSame('module:mymodule', $right->group());
        self::assertSame('My module', $right->groupLabel());
        self::assertSame('Read the sales reports', $right->label());
        self::assertFalse($right->isWrite());
        self::assertFalse($right->isSensitive());
    }

    public function testGroupLabel_WithoutGroup_IsTheModuleName(): void
    {
        self::assertSame('my-module', (new ExtensionRight('my-module.export', 'AdminOrders', 'read', 'Export orders'))->groupLabel());
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function sensitivityProvider(): iterable
    {
        yield 'read' => ['read', false, false];
        yield 'read flagged sensitive' => ['read', true, true];
        yield 'create' => ['create', false, true];
        yield 'update' => ['update', false, true];
        yield 'delete' => ['delete', false, true];
    }

    #[DataProvider('sensitivityProvider')]
    public function testIsSensitive_ForPermissionAndFlag_MatchesExpectation(string $permission, bool $flag, bool $expected): void
    {
        $right = new ExtensionRight('mymodule.data', 'AdminMyModule', $permission, 'Data', null, $flag);

        self::assertSame($expected, $right->isSensitive());
        self::assertSame('read' !== $permission, $right->isWrite());
    }

    /**
     * @return iterable<string, array{string, string, string, string, string|null}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'no module prefix' => ['reports', 'AdminMyModule', 'read', 'Label', null];
        yield 'upper case' => ['MyModule.reports', 'AdminMyModule', 'read', 'Label', null];
        yield 'space' => ['mymodule.read reports', 'AdminMyModule', 'read', 'Label', null];
        yield 'trailing dot' => ['mymodule.', 'AdminMyModule', 'read', 'Label', null];
        yield 'too long' => ['mymodule.' . str_repeat('a', 100), 'AdminMyModule', 'read', 'Label', null];
        yield 'bad tab' => ['mymodule.reports', 'Admin My Module', 'read', 'Label', null];
        yield 'empty tab' => ['mymodule.reports', '', 'read', 'Label', null];
        yield 'bad permission' => ['mymodule.reports', 'AdminMyModule', 'view', 'Label', null];
        yield 'empty label' => ['mymodule.reports', 'AdminMyModule', 'read', '  ', null];
        yield 'html label' => ['mymodule.reports', 'AdminMyModule', 'read', '<b>Label</b>', null];
        yield 'long label' => ['mymodule.reports', 'AdminMyModule', 'read', str_repeat('a', 129), null];
        yield 'html group' => ['mymodule.reports', 'AdminMyModule', 'read', 'Label', '<script>'];
    }

    #[DataProvider('invalidProvider')]
    public function testConstruct_MalformedValue_Throws(string $id, string $tab, string $permission, string $label, ?string $group): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ExtensionRight($id, $tab, $permission, $label, $group);
    }
}
