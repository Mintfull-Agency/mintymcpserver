<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

/**
 * A freshly created token: the only moment the plain secret exists.
 */
final class IssuedToken
{
    public function __construct(
        public readonly Token $token,
        #[\SensitiveParameter]
        public readonly string $plainSecret,
    ) {
    }
}
