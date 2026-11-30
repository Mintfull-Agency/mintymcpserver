<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Security\Capability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapabilityTest extends TestCase
{
    /**
     * @return iterable<string, array{Capability, string}>
     */
    public static function roleProvider(): iterable
    {
        yield 'products read' => [Capability::PRODUCTS_READ, 'ROLE_MOD_TAB_ADMINPRODUCTS_READ'];
        yield 'products delete' => [Capability::PRODUCTS_DELETE, 'ROLE_MOD_TAB_ADMINPRODUCTS_DELETE'];
        yield 'personal data' => [Capability::PERSONAL_DATA_READ, 'ROLE_MOD_TAB_ADMINCUSTOMERS_READ'];
        yield 'cart rules create' => [Capability::CART_RULES_CREATE, 'ROLE_MOD_TAB_ADMINCARTRULES_CREATE'];
        yield 'orders' => [Capability::ORDERS_READ, 'ROLE_MOD_TAB_ADMINORDERS_READ'];
        yield 'stats' => [Capability::STATS_READ, 'ROLE_MOD_TAB_ADMINSTATS_READ'];
    }

    #[DataProvider('roleProvider')]
    public function testPsRole_ForEachCapability_MatchesPrestaShopSlug(Capability $capability, string $expected): void
    {
        self::assertSame($expected, $capability->psRole());
    }

    public function testDefaults_OnInstall_AreReadOnlyWithoutPersonalData(): void
    {
        foreach (Capability::defaults() as $capability) {
            self::assertFalse($capability->isWrite());
            self::assertNotSame(Capability::PERSONAL_DATA_READ, $capability);
        }
    }

    public function testFromValues_WithUnknownAndDuplicates_KeepsKnownOnce(): void
    {
        $result = Capability::fromValues(['products.read', 'nope', 'products.read', 42, 'stats.read']);

        self::assertSame(['products.read', 'stats.read'], Capability::toValues($result));
    }

    public function testIntersect_TwoLists_ReturnsCommonCapabilities(): void
    {
        $result = Capability::intersect(
            [Capability::PRODUCTS_READ, Capability::PRODUCTS_DELETE],
            [Capability::PRODUCTS_DELETE, Capability::STATS_READ]
        );

        self::assertSame([Capability::PRODUCTS_DELETE], $result);
    }
}
