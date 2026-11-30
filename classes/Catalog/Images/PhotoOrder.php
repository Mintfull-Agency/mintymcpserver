<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

/**
 * The order of a product's photos is shared by its shops (image.position): each shop shows
 * its own photos in it. A new order for one shop moves only that shop's photos.
 */
final class PhotoOrder
{
    /**
     * Whether $wanted lists every photo of $shown once.
     *
     * @param list<int> $shown
     * @param list<int> $wanted
     */
    public static function isFullOrder(array $shown, array $wanted): bool
    {
        return count($wanted) === count($shown)
            && [] === array_diff($shown, $wanted)
            && count(array_unique($wanted)) === count($wanted);
    }

    /**
     * The images of the other shops keep their slots; the shop's photos take theirs in the new order.
     *
     * @param list<int> $previous every image of the product, all shops, in their order
     * @param list<int> $shown the photos of the shop
     * @param list<int> $wanted the photos of the shop in the new order (see isFullOrder())
     *
     * @return list<int>
     */
    public static function reorder(array $previous, array $shown, array $wanted): array
    {
        $order = array_values($previous);
        $next = array_values($wanted);
        foreach ($order as $slot => $idImage) {
            if (in_array($idImage, $shown, true)) {
                $order[$slot] = (int) array_shift($next);
            }
        }

        return $order;
    }
}
