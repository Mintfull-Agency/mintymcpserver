<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Combination;

use Mintfull\MintyMcpServer\Combination\CombinationPlanner;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CombinationPlannerTest extends TestCase
{
    public function testByGroup_ValuesInAnyOrder_AreGroupedInBackOfficeOrder(): void
    {
        $groups = CombinationPlanner::byGroup([
            8 => self::value(8, 2, 1, 0),
            2 => self::value(2, 1, 0, 1),
            1 => self::value(1, 1, 0, 0),
            11 => self::value(11, 2, 1, 1),
        ]);

        self::assertSame([1 => [1, 2], 2 => [8, 11]], $groups);
    }

    /**
     * @param array<int, list<int>> $groups
     */
    #[DataProvider('counts')]
    public function testCount_Groups_IsTheProductOfTheirSizes(array $groups, int $expected): void
    {
        self::assertSame($expected, CombinationPlanner::count($groups));
    }

    /**
     * @return iterable<string, array{array<int, list<int>>, int}>
     */
    public static function counts(): iterable
    {
        yield 'no group' => [[], 0];
        yield 'one group' => [[1 => [1, 2, 3]], 3];
        yield 'three sizes and two colours' => [[1 => [1, 2, 3], 2 => [8, 11]], 6];
    }

    public function testCartesian_TwoGroups_GivesOneValueOfEachGroupPerCombination(): void
    {
        self::assertSame(
            [[1, 8], [1, 11], [2, 8], [2, 11]],
            CombinationPlanner::cartesian([1 => [1, 2], 2 => [8, 11]])
        );
        self::assertSame([], CombinationPlanner::cartesian([]));
    }

    public function testKey_SameValuesInAnotherOrder_IsTheSame(): void
    {
        self::assertSame('2-8-11', CombinationPlanner::key([11, 2, 8]));
        self::assertSame(CombinationPlanner::key([8, 2]), CombinationPlanner::key([2, 8, 8]));
    }

    public function testPlan_SomeCombinationsExist_CreatesOnlyTheMissingOnes(): void
    {
        $plan = CombinationPlanner::plan(
            [1 => [1, 2], 2 => [8, 11]],
            [
                40 => ['attribute_ids' => [8, 1], 'shops' => [1, 2]],
                41 => ['attribute_ids' => [2, 11], 'shops' => [2]],
                42 => ['attribute_ids' => [3, 8], 'shops' => [1]],
            ],
            1
        );

        self::assertSame([[1, 11], [2, 8]], $plan['create']);
        self::assertSame([40], $plan['existing']);
        self::assertSame([41], $plan['other_shops_only']);
    }

    public function testPlan_OverTheLimit_IsRefusedBeforeBuildingThem(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('These values make 504 combinations: at most 100 new ones can be generated in one call.');

        CombinationPlanner::plan([1 => range(1, 12), 2 => range(20, 26), 3 => range(30, 35)], [], 1);
    }

    public function testPlan_OverTheLimitButMostExist_CreatesTheRest(): void
    {
        $existing = [];
        foreach (CombinationPlanner::cartesian([1 => [1, 2, 3], 2 => [8, 11]]) as $i => $ids) {
            if ($i < 4) {
                $existing[100 + $i] = ['attribute_ids' => $ids, 'shops' => [1]];
            }
        }

        $plan = CombinationPlanner::plan([1 => [1, 2, 3], 2 => [8, 11]], $existing, 1, 2);

        self::assertSame([[3, 8], [3, 11]], $plan['create']);
        self::assertCount(4, $plan['existing']);
    }

    public function testPlan_ExistingCombinationsOutsideTheRequest_DoNotRaiseTheCap(): void
    {
        $existing = [
            40 => ['attribute_ids' => [8], 'shops' => [1]],
            41 => ['attribute_ids' => [1, 8], 'shops' => [1]],
            42 => ['attribute_ids' => [2, 3], 'shops' => [1]],
        ];

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('These values make 3 combinations: at most 2 new ones can be generated in one call.');

        CombinationPlanner::plan([1 => [1, 2, 3]], $existing, 1, 2);
    }

    /**
     * @return array{id_attribute: int, id_attribute_group: int, group_position: int, position: int}
     */
    private static function value(int $id, int $group, int $groupPosition, int $position): array
    {
        return ['id_attribute' => $id, 'id_attribute_group' => $group, 'group_position' => $groupPosition, 'position' => $position];
    }
}
