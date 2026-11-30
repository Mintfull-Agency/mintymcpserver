<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Stock;

/**
 * Filters of the stock movements list, as the Movements tab of Catalog > Stock offers them.
 */
final class MovementFilter
{
    public function __construct(
        public readonly ?int $idProduct = null,
        public readonly ?int $idCombination = null,
        public readonly ?int $idReason = null,
        public readonly ?int $idEmployee = null,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
    ) {
    }
}
