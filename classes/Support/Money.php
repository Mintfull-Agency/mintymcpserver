<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

final class Money
{
    public static function round(mixed $amount): float
    {
        return round((float) $amount, 2);
    }
}
