<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Runs a core call in the "all shops" context, as the back office does when an object is deleted
 * everywhere: AttributeGroup::delete() and ProductAttribute::delete() only remove the values and
 * combinations in that context once multistore is on. The shop context of the token is restored after.
 */
final class AllShopsContext
{
    /**
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    public static function run(int $idShop, callable $call): mixed
    {
        \Shop::setContext(\Shop::CONTEXT_ALL);
        try {
            return $call();
        } finally {
            \Shop::setContext(\Shop::CONTEXT_SHOP, $idShop);
        }
    }
}
