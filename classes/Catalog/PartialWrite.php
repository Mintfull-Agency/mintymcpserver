<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

/**
 * A bulk write that failed half-way: $done says, for the agent, what was already written, so it
 * is never told that nothing was saved. The cause is kept for the logs only (it may carry SQL).
 */
final class PartialWrite extends \RuntimeException
{
    public function __construct(public readonly string $done, \Throwable $cause)
    {
        parent::__construct($cause->getMessage(), 0, $cause);
    }
}
