<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin;

use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Request fields read the same way on PrestaShop 8 (Symfony 4.4) and 9 (Symfony 6.4).
 */
final class RequestInput
{
    /**
     * An array field of the request (checkboxes named "field[]"), [] when absent or not an array.
     *
     * ParameterBag::all($key) only exists from Symfony 5 (PrestaShop 9): on PrestaShop 8 the key is
     * ignored and the whole bag comes back.
     *
     * @return array<int|string, mixed>
     */
    public static function arrayField(ParameterBag $bag, string $key): array
    {
        $value = $bag->all()[$key] ?? [];

        return is_array($value) ? $value : [];
    }
}
