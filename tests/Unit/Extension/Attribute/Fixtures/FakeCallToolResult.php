<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Extension\Attribute\Fixtures;

/**
 * Same shape as the SDK's Mcp\Schema\Result\CallToolResult once encoded.
 */
final class FakeCallToolResult
{
    /**
     * @param list<object> $content
     * @param array<string, mixed>|null $structuredContent
     */
    public function __construct(
        public readonly array $content,
        public readonly bool $isError = false,
        public readonly ?array $structuredContent = null,
    ) {
    }
}
