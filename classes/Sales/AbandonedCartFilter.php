<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Sales;

/**
 * Which carts count as abandoned: created in the period, older than the cut-off, never ordered.
 */
final class AbandonedCartFilter
{
    public const CUSTOMER_TYPES = ['any', 'registered', 'guest', 'anonymous'];

    /**
     * @param string $from first creation date (Y-m-d H:i:s)
     * @param string $to last creation date (Y-m-d H:i:s)
     * @param string $createdBefore carts younger than this are still in progress (Y-m-d H:i:s)
     * @param string $customerType one of CUSTOMER_TYPES
     */
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $createdBefore,
        public readonly string $customerType = 'any',
        public readonly ?int $idCustomer = null,
    ) {
    }
}
