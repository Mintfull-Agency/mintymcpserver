<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * An expected failure of a tool. Its message, error code and hint are returned to the AI client
 * as is, so they must tell the user what went wrong and how to fix it, without internal details.
 *
 * @api
 */
class ToolException extends \RuntimeException
{
    /**
     * @param array<string, string> $fields argument name => problem, for validation errors
     */
    public function __construct(
        string $message,
        private readonly ?string $hint = null,
        private readonly array $fields = [],
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'tool_error';
    }

    public function auditStatus(): string
    {
        return 'invalid';
    }

    public function hint(): ?string
    {
        return $this->hint;
    }

    /**
     * @return array<string, string>
     */
    public function fields(): array
    {
        return $this->fields;
    }
}
