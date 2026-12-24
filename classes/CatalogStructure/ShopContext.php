<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Runs a core call in a given shop context, then puts back the context it was called in: that of the
 * token on the MCP endpoint, whatever the employee picked in the back office (an undo from the history).
 */
final class ShopContext
{
    /**
     * @template T
     *
     * @param int $context \Shop::CONTEXT_SHOP, CONTEXT_GROUP or CONTEXT_ALL
     * @param int|null $id the shop or shop group of that context
     * @param callable(): T $call
     *
     * @return T
     */
    public static function run(int $context, ?int $id, callable $call): mixed
    {
        $previous = \Shop::getContext();
        $previousId = match ($previous) {
            \Shop::CONTEXT_SHOP => \Shop::getContextShopID(),
            \Shop::CONTEXT_GROUP => \Shop::getContextShopGroupID(),
            default => null,
        };
        \Shop::setContext($context, $id);
        try {
            return $call();
        } finally {
            \Shop::setContext($previous, null === $previousId ? null : (int) $previousId);
        }
    }
}
