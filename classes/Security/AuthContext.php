<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

use Mintfull\MintyMcpServer\Dto\Token;

/**
 * Who is calling, for which shop, with which effective rights.
 *
 * @api
 */
final class AuthContext
{
    public function __construct(
        public readonly Token $token,
        public readonly \Employee $employee,
        public readonly int $idShop,
        public readonly int $idLang,
        public readonly AccessReport $access,
        public readonly string $clientIp,
    ) {
    }

    public function can(RightInterface $capability): bool
    {
        return $this->access->allows($capability);
    }

    public function canReadPersonalData(): bool
    {
        return $this->can(Capability::PERSONAL_DATA_READ);
    }
}
