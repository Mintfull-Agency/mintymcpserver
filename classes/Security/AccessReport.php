<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

/**
 * Result of the permission intersection for one token, at one point in time.
 */
final class AccessReport
{
    /**
     * @param list<RightInterface> $effective
     * @param array<string, DenialReason> $denials keyed by right identifier
     */
    public function __construct(
        public readonly array $effective,
        public readonly array $denials,
    ) {
    }

    /**
     * Compared by identifier: a module may pass its own instance of an extension right.
     */
    public function allows(RightInterface $capability): bool
    {
        foreach ($this->effective as $effective) {
            if ($effective->id() === $capability->id()) {
                return true;
            }
        }

        return false;
    }

    public function denialFor(RightInterface $capability): ?DenialReason
    {
        return $this->denials[$capability->id()] ?? null;
    }
}
