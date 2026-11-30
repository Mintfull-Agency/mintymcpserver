<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Admin;

use Mintfull\MintyMcpServer\Admin\RightsSummary;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RightsSummaryTest extends TestCase
{
    private static function summary(): RightsSummary
    {
        return new RightsSummary(
            Capability::cases(),
            Capability::presets(),
            ['read' => 'Look only', 'catalog' => 'Manage the catalog', 'full' => 'Everything'],
            ['products' => 'Products', 'orders' => 'Orders', 'customers' => 'Customers'],
            ['read' => 'view', 'create' => 'create', 'update' => 'edit', 'delete' => 'delete']
        );
    }

    /**
     * @return iterable<string, array{list<RightInterface>, string}>
     */
    public static function providePresets(): iterable
    {
        yield 'look only' => [Capability::defaults(), 'Look only'];
        yield 'catalog' => [Capability::presets()['catalog'], 'Manage the catalog'];
        yield 'everything, in another order' => [array_reverse(Capability::cases()), 'Everything'];
    }

    /**
     * @param list<RightInterface> $rights
     */
    #[DataProvider('providePresets')]
    public function testSummarize_ExactPreset_GivesItsName(array $rights, string $expected): void
    {
        $summary = self::summary()->summarize($rights);

        self::assertSame($expected, $summary['preset']);
        self::assertSame(count($rights), $summary['count']);
    }

    public function testSummarize_PresetMinusOneRight_ListsTheGroups(): void
    {
        $rights = array_values(array_filter(Capability::defaults(), static fn (Capability $right): bool => Capability::SEO_READ !== $right));

        self::assertNull(self::summary()->summarize($rights)['preset']);
    }

    public function testSummarize_CustomRights_OneLinePerGroupInCatalogOrder(): void
    {
        $summary = self::summary()->summarize([
            Capability::ORDERS_UPDATE,
            Capability::PRODUCTS_READ,
            Capability::ORDERS_READ,
            Capability::ORDERS_REFUND,
            Capability::PRODUCTS_DELETE,
        ]);

        self::assertNull($summary['preset']);
        self::assertSame([
            ['label' => 'Products', 'permissions' => ['view', 'delete']],
            ['label' => 'Orders', 'permissions' => ['view', 'edit']],
        ], $summary['groups']);
        self::assertSame(5, $summary['count']);
    }

    public function testSummarize_UnknownGroupLabel_FallsBackToTheKeyAfterKnownGroups(): void
    {
        $module = new ExtensionRight('mymodule.reports.read', 'AdminMyReports', 'read', 'Read the reports', 'My reports');

        $groups = self::summary()->summarize([$module, Capability::CUSTOMERS_READ])['groups'];

        self::assertSame('Customers', $groups[0]['label']);
        self::assertSame($module->group(), $groups[1]['label']);
    }

    public function testSummarize_NoRight_NoPresetAndNoGroup(): void
    {
        self::assertSame(['preset' => null, 'groups' => [], 'count' => 0], self::summary()->summarize([]));
    }
}
