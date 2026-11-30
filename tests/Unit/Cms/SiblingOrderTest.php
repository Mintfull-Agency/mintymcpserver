<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Cms;

use Mintfull\MintyMcpServer\Cms\SiblingOrder;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SiblingOrderTest extends TestCase
{
    /**
     * @param list<int> $ordered
     * @param list<int> $visible
     * @param list<int> $expected
     */
    #[DataProvider('moves')]
    public function testPlace_Move_PutsTheItemAmongTheVisibleSiblings(array $ordered, array $visible, int $id, ?int $position, array $expected): void
    {
        self::assertSame($expected, SiblingOrder::place($ordered, $visible, $id, $position));
    }

    /**
     * @return array<string, array{list<int>, list<int>, int, int|null, list<int>}>
     */
    public static function moves(): array
    {
        return [
            'first' => [[1, 2, 3], [1, 2, 3], 9, 1, [9, 1, 2, 3]],
            'last by default' => [[1, 2, 3], [1, 2, 3], 9, null, [1, 2, 3, 9]],
            'reorder in place' => [[1, 2, 3], [1, 2, 3], 3, 1, [3, 1, 2]],
            'position past the end' => [[1, 2], [1, 2], 9, 7, [1, 2, 9]],
            // 5 and 6 belong to another shop: they keep their place.
            'before a visible sibling' => [[5, 1, 6, 2], [1, 2], 9, 2, [5, 1, 6, 9, 2]],
            'last after the last visible one' => [[1, 5, 2, 6], [1, 2], 9, null, [1, 5, 2, 9, 6]],
            'nothing visible' => [[5, 6], [], 9, 1, [5, 6, 9]],
            'empty category' => [[], [], 9, null, [9]],
        ];
    }

    public function testPlace_ZeroPosition_Throws(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        SiblingOrder::place([1], [1], 9, 0);
    }
}
