<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Confirmation;

/**
 * A confirmation token just issued by a dry run. The plain token only exists here and in the
 * answer to the client: the database keeps its SHA-256 hash.
 *
 * @api
 */
final class IssuedConfirmation
{
    public function __construct(
        public readonly string $token,
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }
}
