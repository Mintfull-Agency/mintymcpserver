<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Admin;

use Mintfull\MintyMcpServer\Admin\SensitiveRight;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SensitiveRightTest extends TestCase
{
    /**
     * @return iterable<string, array{RightInterface, bool}>
     */
    public static function provideRights(): iterable
    {
        yield 'delete products' => [Capability::PRODUCTS_DELETE, true];
        yield 'cancel orders' => [Capability::ORDERS_DELETE, true];
        yield 'refund' => [Capability::ORDERS_REFUND, true];
        yield 'personal data' => [Capability::PERSONAL_DATA_READ, true];
        yield 'switch modules off' => [Capability::MODULES_UPDATE, true];
        yield 'clear the cache' => [Capability::CACHE_CLEAR, true];
        yield 'update products' => [Capability::PRODUCTS_UPDATE, false];
        yield 'create cart rules' => [Capability::CART_RULES_CREATE, false];
        yield 'read orders' => [Capability::ORDERS_READ, false];
        yield 'module delete right' => [new ExtensionRight('mymodule.reports.delete', 'AdminMyReports', 'delete', 'Delete reports'), true];
        yield 'module write right' => [new ExtensionRight('mymodule.reports.update', 'AdminMyReports', 'update', 'Edit reports'), false];
        yield 'module read right declared sensitive' => [new ExtensionRight('mymodule.emails.read', 'AdminMyReports', 'read', 'Read e-mails', null, true), true];
        yield 'module plain read right' => [new ExtensionRight('mymodule.reports.read', 'AdminMyReports', 'read', 'Read reports'), false];
    }

    #[DataProvider('provideRights')]
    public function testIsHighlighted_Right_OnlyHardToUndoOrPersonal(RightInterface $right, bool $expected): void
    {
        self::assertSame($expected, SensitiveRight::isHighlighted($right));
    }

    public function testIsHighlighted_AllBuiltInRights_FarFewerThanTheWriteRights(): void
    {
        $highlighted = array_filter(Capability::cases(), static fn (Capability $right): bool => SensitiveRight::isHighlighted($right));
        $writes = array_filter(Capability::cases(), static fn (Capability $right): bool => $right->isWrite());

        self::assertLessThan(count($writes) / 2, count($highlighted));
    }
}
