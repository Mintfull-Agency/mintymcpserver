<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

/**
 * An archive kept for download: who may fetch it (the connection that asked for it, on its shop) and until when.
 */
final class StoredExport
{
    public function __construct(
        public readonly string $id,
        public readonly int $idShop,
        public readonly int $idToken,
        public readonly string $fileName,
        public readonly int $size,
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }
}
