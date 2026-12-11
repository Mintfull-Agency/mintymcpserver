<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * The tool call a price write belongs to: who makes it, and whether the user confirmed a write above
 * the limits of the shop (confirm_over_limit).
 */
final class GuardedCall
{
    public function __construct(
        public readonly string $tool,
        public readonly AuthContext $context,
        public readonly bool $confirmed,
    ) {
    }

    public static function of(string $tool, Args $args, AuthContext $context): self
    {
        return new self($tool, $context, (bool) $args->bool(PriceGuard::CONFIRM_ARGUMENT, false));
    }
}
