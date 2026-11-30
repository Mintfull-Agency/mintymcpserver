<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Cms;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Order of the pages (or categories) of one CMS category after a move. Positions are
 * shared by every shop, but the user only sees the items of their own shop.
 */
final class SiblingOrder
{
    /**
     * @param list<int> $ordered every sibling, in their current order
     * @param list<int> $visible the siblings on the user's shop
     * @param int $id the item moved in
     * @param int|null $position 1-based among the visible siblings; null puts it last
     *
     * @return list<int> every sibling, in their new order
     */
    public static function place(array $ordered, array $visible, int $id, ?int $position): array
    {
        $ordered = array_values(array_filter($ordered, static fn (int $other): bool => $other !== $id));
        $visible = array_values(array_filter($visible, static fn (int $other): bool => $other !== $id && in_array($other, $ordered, true)));

        if (null !== $position && $position < 1) {
            throw new InvalidArgumentsException('position starts at 1.', null, ['position' => 'starts at 1']);
        }
        if (null !== $position && $position <= count($visible)) {
            $at = (int) array_search($visible[$position - 1], $ordered, true);
        } elseif ([] !== $visible) {
            // Right after the last item the user sees, not after the other shops' ones.
            $at = (int) array_search($visible[count($visible) - 1], $ordered, true) + 1;
        } else {
            $at = count($ordered);
        }
        array_splice($ordered, $at, 0, [$id]);

        return $ordered;
    }
}
