<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ProductComment;

/**
 * The native "productcomments" module (Product Comments), whose reviews the product comment tools read
 * and moderate. Its tables are the same from version 5 to 9 (PrestaShop 8.1.0 ships 5.0.3, 8.1.7 to 9.0
 * ship 7.0.0, 9.1 ships 8.0.0, 9.2 ships 9.0.0).
 */
final class ProductCommentsModule
{
    public const NAME = 'productcomments';

    /**
     * Whether the module is installed and enabled on the current shop: the tools are only registered then.
     */
    public static function isAvailable(): bool
    {
        return \Module::isInstalled(self::NAME) && \Module::isEnabled(self::NAME);
    }
}
