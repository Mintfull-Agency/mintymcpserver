<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ProductComment;

/**
 * Filters of the review list. Every one is optional; they add up.
 */
final class ReviewFilter
{
    /**
     * @param float|null $gradeMin average grade at least (0 to 5)
     * @param float|null $gradeMax average grade at most (0 to 5)
     * @param string|null $from posted on or after (Y-m-d H:i:s)
     * @param string|null $to posted on or before (Y-m-d H:i:s)
     */
    public function __construct(
        public readonly ?ReviewStatus $status = null,
        public readonly ?int $idProduct = null,
        public readonly ?float $gradeMin = null,
        public readonly ?float $gradeMax = null,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
    ) {
    }
}
