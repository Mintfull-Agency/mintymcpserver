<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

/**
 * Stands in for the value objects an MCP attribute builds in its arguments (ToolAnnotations,
 * Icon...) when the library that defines them is not installed on the shop: reading the
 * attribute arguments evaluates "new ToolAnnotations(readOnlyHint: true)", and this class
 * receives those arguments instead of failing on an unknown class.
 *
 * @internal
 */
final class AttributeValue
{
    /** @var array<int|string, mixed> */
    public readonly array $arguments;

    public function __construct(mixed ...$arguments)
    {
        $this->arguments = $arguments;
    }
}
