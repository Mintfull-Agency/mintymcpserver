<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

/**
 * Normalised cart rule changes coming from a tool call.
 */
final class CartRuleChanges
{
    /**
     * @param array<string, scalar> $scalarFields CartRule property => value
     * @param array<int, string>|null $names [id_lang => name]
     */
    public function __construct(
        public readonly array $scalarFields,
        public readonly ?array $names,
        public readonly bool $generateCode,
    ) {
    }

    public function isEmpty(): bool
    {
        return [] === $this->scalarFields && null === $this->names && !$this->generateCode;
    }
}
