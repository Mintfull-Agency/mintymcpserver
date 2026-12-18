<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Admin;

use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * Which rights get the "sensitive" mark on the rights lists. Marking every write right made the
 * mark meaningless; it is kept for what is hard to undo or exposes people: deletions, refunds,
 * personal data, switching modules off, clearing the cache, e-mailing customers and moderating product
 * reviews (deletion included). Display only: the access rules (RightInterface::isSensitive()) do not change.
 */
final class SensitiveRight
{
    private const BUILT_IN = [
        Capability::ORDERS_REFUND,
        Capability::PERSONAL_DATA_READ,
        Capability::MODULES_UPDATE,
        Capability::CACHE_CLEAR,
        Capability::CUSTOMER_SERVICE_REPLY,
        Capability::PRODUCT_COMMENTS_MODERATE,
        Capability::CUSTOMER_MESSAGES_SEND,
    ];

    public static function isHighlighted(RightInterface $right): bool
    {
        if ('delete' === $right->permission()) {
            return true;
        }
        if ($right instanceof Capability) {
            return in_array($right, self::BUILT_IN, true);
        }

        // A module right: a read right is only sensitive when its module says so (personal data...).
        return $right->isSensitive() && !$right->isWrite();
    }
}
