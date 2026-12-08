<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Combination;

use Mintfull\MintyMcpServer\Exception\ToolException;

/**
 * A generation stopped by an error: the combinations created before it stay, and are given so
 * that the caller can finish their setup (default combination) before reporting the error.
 */
final class GenerationFailed extends ToolException
{
    /**
     * @param list<int> $created ids of the combinations created before the error
     */
    public function __construct(string $message, ?string $hint, public readonly array $created)
    {
        parent::__construct($message, $hint);
    }
}
