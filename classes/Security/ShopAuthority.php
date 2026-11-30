<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

use Mintfull\MintyMcpServer\Exception\ForbiddenException;

/**
 * Multistore rule shared by every write on data used by several shops (products, categories,
 * cart rules): the employee must be allowed on each of those shops, as in the back office.
 */
final class ShopAuthority
{
    /**
     * @param list<int> $shopIds shops the object is used by
     */
    public static function assertManagesAll(array $shopIds, \Employee $employee, string $what): void
    {
        // Counted on every shop, active or not: switching the multistore feature off must not
        // lift the check on an installation that still holds several shops.
        if ($employee->isSuperAdmin() || \Shop::getTotalShops(false) <= 1) {
            return;
        }

        foreach ($shopIds as $idShop) {
            if (!$employee->hasAuthOnShop($idShop)) {
                throw new ForbiddenException(
                    sprintf('This %s is also used by shops your employee account cannot manage.', $what),
                    'Change it from the back office with an account allowed on all its shops.'
                );
            }
        }
    }
}
