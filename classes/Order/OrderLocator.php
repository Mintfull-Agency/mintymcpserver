<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;

/**
 * Finds an order of the token's shop (or of its shop group when orders are shared) and,
 * before a write, checks that the employee manages the shop the order belongs to.
 */
class OrderLocator
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderInspector $inspector,
    ) {
    }

    /**
     * @return array<string, mixed> the facts of OrderInspector::facts()
     */
    public function read(int $idOrder, int $idShop): array
    {
        if (!$this->orders->isVisibleInShop($idOrder, $idShop)) {
            throw new NotFoundException(sprintf('Order #%d does not exist in this shop.', $idOrder), 'Find the right id with orders_search.');
        }
        $facts = $this->inspector->facts($idOrder);
        if (null === $facts) {
            throw new NotFoundException(sprintf('Order #%d does not exist.', $idOrder), 'Find the right id with orders_search.');
        }

        return $facts;
    }

    /**
     * @return array<string, mixed> the facts of OrderInspector::facts()
     */
    public function forWrite(int $idOrder, int $idShop, \Employee $employee): array
    {
        $facts = $this->read($idOrder, $idShop);
        // Shop groups may share orders: changing one also requires authority on its own shop.
        ShopAuthority::assertManagesAll([(int) $facts['id_shop']], $employee, 'order');

        return $facts;
    }

    public function inspector(): OrderInspector
    {
        return $this->inspector;
    }
}
