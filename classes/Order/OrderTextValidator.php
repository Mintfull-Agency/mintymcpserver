<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Support\ScriptUrl;

/**
 * The PrestaShop validators applied to the texts the order tools write.
 */
class OrderTextValidator
{
    /**
     * A name as PrestaShop accepts it for a payment method or a discount (no < > = { }).
     */
    public function isName(string $value): bool
    {
        return \Validate::isGenericName($value);
    }

    /**
     * A free text shown in the back office or on a PDF (invoice note): no script, no script URL.
     */
    public function isCleanText(string $value): bool
    {
        return \Validate::isCleanHtml($value) && !ScriptUrl::htmlHasScriptUrl($value);
    }
}
