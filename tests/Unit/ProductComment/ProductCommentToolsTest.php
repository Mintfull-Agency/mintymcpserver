<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ProductComment;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Mcp\Compact\ToolSearch;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\ModuleGuard\GuardedToolProvider;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleGuard;
use Mintfull\MintyMcpServer\ModuleGuard\ModuleRequirements;
use Mintfull\MintyMcpServer\ProductComment\ModerationAction;
use Mintfull\MintyMcpServer\ProductComment\ProductCommentService;
use Mintfull\MintyMcpServer\ProductComment\ReviewFilter;
use Mintfull\MintyMcpServer\ProductComment\ReviewStatus;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\DenialReason;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\ProductCommentTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ProductCommentToolsTest extends TestCase
{
    private const NAMES = ['product_comments_list', 'product_comment_get', 'product_comment_moderate'];

    private ProductCommentService&MockObject $service;

    protected function setUp(): void
    {
        $this->service = $this->createMock(ProductCommentService::class);
    }

    /**
     * @return iterable<string, array{string, Capability, list<Capability>, bool}>
     */
    public static function expectedRights(): iterable
    {
        yield 'list' => ['product_comments_list', Capability::PRODUCT_COMMENTS_READ, [], true];
        yield 'get' => ['product_comment_get', Capability::PRODUCT_COMMENTS_READ, [], true];
        yield 'moderate' => ['product_comment_moderate', Capability::PRODUCT_COMMENTS_MODERATE, [Capability::PRODUCT_COMMENTS_READ, Capability::MODULES_READ], false];
    }

    /**
     * @param list<Capability> $alsoRequires
     */
    #[DataProvider('expectedRights')]
    public function testGetTools_EachTool_HasItsRights(string $name, Capability $capability, array $alsoRequires, bool $readOnly): void
    {
        $tool = $this->tool($name);

        self::assertSame([$capability, $alsoRequires, $readOnly], [$tool->capability, $tool->alsoRequires, $tool->readOnly]);
    }

    public function testGetTools_Moderate_IsDestructiveAndNotRecordedInTheHistory(): void
    {
        $tool = $this->tool('product_comment_moderate');

        self::assertTrue($tool->destructive);
        self::assertFalse($tool->undoable);
        self::assertFalse(UndoPolicy::records($tool));
        // The module guard reads this default: without it, a call that leaves dry_run out counts as a write.
        self::assertTrue($tool->properties['dry_run']['default'] ?? null);
    }

    public function testList_Filters_AreTurnedIntoAReviewFilter(): void
    {
        $this->service->expects(self::once())->method('search')
            ->with(
                self::callback(static fn (ReviewFilter $filter): bool => ReviewStatus::REPORTED === $filter->status && 12 === $filter->idProduct
                    && 1.0 === $filter->gradeMin && 3.5 === $filter->gradeMax
                    && '2026-11-01 00:00:00' === $filter->from && '2026-11-30 23:59:59' === $filter->to),
                1,
                1,
                10,
                5,
                false
            )
            ->willReturn(['reviews' => []]);

        $this->call('product_comments_list', [
            'status' => 'reported',
            'id_product' => 12,
            'grade_min' => 1,
            'grade_max' => 3.5,
            'date_from' => '2026-11-01',
            'date_to' => '2026-11-30',
            'limit' => 10,
            'offset' => 5,
        ]);
    }

    public function testList_NoFilter_PassesAnEmptyFilterAndThePersonalDataRight(): void
    {
        $this->service->expects(self::once())->method('search')
            ->with(self::equalTo(new ReviewFilter()), 1, 1, 20, 0, true)
            ->willReturn(['reviews' => []]);

        $this->call('product_comments_list', [], true);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidFilters(): iterable
    {
        yield 'unknown status' => [['status' => 'abuse']];
        yield 'grade above 5' => [['grade_min' => 6]];
        yield 'grades swapped' => [['grade_min' => 4, 'grade_max' => 2]];
        yield 'dates swapped' => [['date_from' => '2026-12-01', 'date_to' => '2026-11-01']];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidFilters')]
    public function testList_InvalidFilter_IsRefused(array $arguments): void
    {
        $this->service->expects(self::never())->method('search');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('product_comments_list', $arguments);
    }

    public function testGet_PassesThePersonalDataRight(): void
    {
        $this->service->expects(self::once())->method('get')->with(7, 1, 1, false)->willReturn([]);

        $this->call('product_comment_get', ['id_product_comment' => 7]);
    }

    public function testModerate_Default_IsADryRun(): void
    {
        $this->service->expects(self::once())->method('moderate')
            ->with(7, ModerationAction::REJECT, true, 1, 1, 0, false)
            ->willReturn(['dry_run' => true]);

        $this->call('product_comment_moderate', ['id_product_comment' => 7, 'action' => 'reject']);
    }

    public function testModerate_Confirmed_PassesTheAction(): void
    {
        $this->service->expects(self::once())->method('moderate')
            ->with(7, ModerationAction::CLEAR_REPORTS, false, 1, 1, 0, true)
            ->willReturn(['dry_run' => false]);

        $this->call('product_comment_moderate', ['id_product_comment' => 7, 'action' => 'clear_reports', 'dry_run' => false], true);
    }

    public function testModerate_UnknownAction_IsRefused(): void
    {
        $this->service->expects(self::never())->method('moderate');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('product_comment_moderate', ['id_product_comment' => 7, 'action' => 'hide']);
    }

    public function testRegister_ModuleActive_OffersTheTools(): void
    {
        $registry = new ToolRegistry();

        ProductCommentTools::register($registry, $this->tools(), true);

        foreach (self::NAMES as $name) {
            self::assertNotNull($registry->get($name), $name);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function guardedModerations(): iterable
    {
        yield 'dry_run left out' => [[], 'beforeRead'];
        yield 'dry run' => [['dry_run' => true], 'beforeRead'];
        yield 'confirmed' => [['dry_run' => false], 'beforeWrite'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('guardedModerations')]
    public function testModerate_ThroughTheGuard_RefusesBeforeTheModuleTablesAreTouched(array $arguments, string $check): void
    {
        $guard = $this->createMock(ModuleGuard::class);
        $guard->expects(self::once())->method($check)->willThrowException(new ConflictException('refused'));
        $this->service->expects(self::never())->method('moderate');
        $registry = new ToolRegistry();
        ProductCommentTools::register($registry, new GuardedToolProvider($this->tools(), ModuleRequirements::productComments(), $guard), true);
        $tool = $registry->get('product_comment_moderate');
        self::assertNotNull($tool);

        $this->expectException(ConflictException::class);

        ($tool->handler)(new Args($arguments + ['id_product_comment' => 7, 'action' => 'reject']), $this->context(true, Capability::cases()));
    }

    public function testRegister_ModuleAbsent_OffersNothingButKeepsTheNames(): void
    {
        $registry = new ToolRegistry();
        $tools = $this->tools();

        ProductCommentTools::register($registry, $tools, false);

        foreach (self::NAMES as $name) {
            self::assertNull($registry->get($name), $name);
        }
        // Another module may not take one of these names where productcomments is missing.
        $this->expectException(\InvalidArgumentException::class);
        $registry->add($tools->getTools()[0]);
    }

    public function testRegister_ModuleAbsent_NothingIsVisibleEvenWithEveryRight(): void
    {
        $registry = new ToolRegistry();
        ProductCommentTools::register($registry, $this->tools(), false);

        self::assertSame([], $registry->visibleFor($this->context(true, Capability::cases())));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function searches(): iterable
    {
        yield 'french list' => ['avis clients signalés', 'product_comments_list'];
        yield 'french moderation' => ['approuver un avis produit', 'product_comment_moderate'];
        yield 'english' => ['moderate product reviews', 'product_comment_moderate'];
        yield 'english read' => ['read a product review', 'product_comment_get'];
    }

    #[DataProvider('searches')]
    public function testCompactSearch_Query_FindsTheTool(string $query, string $expected): void
    {
        $results = (new ToolSearch())->search($query, $this->tools()->getTools(), 2);

        self::assertContains($expected, array_map(static fn (array $result): string => $result['tool']->name, $results));
    }

    public function testCapabilities_MapToTheModulePermissionsOfTheProfile(): void
    {
        self::assertSame('ROLE_MOD_MODULE_PRODUCTCOMMENTS_READ', Capability::PRODUCT_COMMENTS_READ->psRole());
        self::assertSame('ROLE_MOD_MODULE_PRODUCTCOMMENTS_UPDATE', Capability::PRODUCT_COMMENTS_MODERATE->psRole());
        self::assertSame(['view', 'configure'], [Capability::PRODUCT_COMMENTS_READ->permissionLabel(), Capability::PRODUCT_COMMENTS_MODERATE->permissionLabel()]);
        self::assertNull(Capability::PRODUCTS_READ->permissionModule());
        self::assertSame('ROLE_MOD_TAB_ADMINPRODUCTS_READ', Capability::PRODUCTS_READ->psRole());
    }

    public function testCapabilities_DenialHint_NamesTheModulePermission(): void
    {
        $hint = DenialReason::NOT_ALLOWED_BY_EMPLOYEE_PROFILE->hint(Capability::PRODUCT_COMMENTS_MODERATE);

        self::assertStringContainsString('"configure" permission on the productcomments module', $hint);
    }

    public function testCapabilities_OnlyTheFullPresetHoldsThem(): void
    {
        $presets = Capability::presets();
        foreach ([Capability::PRODUCT_COMMENTS_READ, Capability::PRODUCT_COMMENTS_MODERATE] as $right) {
            self::assertNotContains($right, $presets['read'], $right->value);
            self::assertNotContains($right, $presets['catalog'], $right->value);
            self::assertContains($right, $presets['full'], $right->value);
            self::assertSame('products', $right->group());
        }
        self::assertFalse(Capability::PRODUCT_COMMENTS_READ->isWrite());
        self::assertTrue(Capability::PRODUCT_COMMENTS_MODERATE->isWrite());
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $arguments, bool $canReadPersonalData = false): array
    {
        $result = ($this->tool($name)->handler)(new Args($arguments), $this->context($canReadPersonalData));
        self::assertIsArray($result);

        return $result;
    }

    private function tool(string $name): ToolDefinition
    {
        foreach ($this->tools()->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    private function tools(): ProductCommentTools
    {
        return new ProductCommentTools($this->service);
    }

    /**
     * @param list<Capability>|null $rights
     */
    private function context(bool $canReadPersonalData, ?array $rights = null): AuthContext
    {
        $effective = $rights ?? [Capability::PRODUCT_COMMENTS_READ, Capability::PRODUCT_COMMENTS_MODERATE];
        if ($canReadPersonalData) {
            $effective[] = Capability::PERSONAL_DATA_READ;
        }

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
