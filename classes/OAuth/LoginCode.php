<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

/**
 * E-mail code waiting to be typed on the OAuth login page. Only a keyed hash of the code is kept.
 */
final class LoginCode
{
    public function __construct(
        public readonly int $id,
        public readonly int $idEmployee,
        public readonly int $idShop,
        public readonly string $codeHash,
        public readonly int $attempts,
        public readonly int $sends,
        public readonly int $expiresAt,
        public readonly int $lastSentAt,
        public readonly bool $verified,
    ) {
    }
}
