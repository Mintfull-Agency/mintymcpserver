<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Dto;

final class OAuthClient
{
    public const AUTH_NONE = 'none';

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        public readonly int $id,
        public readonly string $clientId,
        public readonly ?string $secretHash,
        public readonly string $name,
        public readonly array $redirectUris,
        public readonly string $authMethod,
        public readonly int $idShop,
    ) {
    }

    public function isPublic(): bool
    {
        return self::AUTH_NONE === $this->authMethod;
    }
}
