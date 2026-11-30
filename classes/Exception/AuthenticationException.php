<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Exception;

/**
 * The HTTP request cannot reach the MCP server (401 or 403).
 */
class AuthenticationException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 401,
        public readonly ?int $idToken = null,
        public readonly ?int $idEmployee = null,
        public readonly ?string $hint = null,
        public readonly bool $credentialsMissing = false,
    ) {
        parent::__construct($message);
    }
}
