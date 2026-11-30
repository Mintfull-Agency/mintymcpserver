<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

use Mintfull\MintyMcpServer\Security\RightInterface;

final class OAuthCode
{
    /**
     * @param list<RightInterface> $scopes
     */
    public function __construct(
        public readonly int $id,
        public readonly int $idClient,
        public readonly int $idEmployee,
        public readonly int $idShop,
        public readonly array $scopes,
        public readonly string $redirectUri,
        public readonly string $codeChallenge,
        public readonly ?string $resource,
        public readonly \DateTimeImmutable $expiresAt,
        public readonly bool $used,
        public readonly ?int $idToken,
    ) {
    }
}
