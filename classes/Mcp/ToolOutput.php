<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp;

/**
 * A tool answer that also carries pictures, so the AI client can look at them
 * (product photo previews). Plain tools simply return an array.
 *
 * @api
 */
final class ToolOutput
{
    /**
     * @param array<string, mixed> $data structured result
     * @param list<array{label: string, mimeType: string, data: string}> $images raw (not encoded) image bytes
     */
    public function __construct(
        public readonly array $data,
        public readonly array $images = [],
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function data(array $data): self
    {
        return new self($data);
    }

    public function withImage(string $label, string $bytes, string $mimeType = 'image/jpeg'): self
    {
        return new self($this->data, array_merge($this->images, [['label' => $label, 'mimeType' => $mimeType, 'data' => $bytes]]));
    }
}
