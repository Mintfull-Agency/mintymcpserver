<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;

/**
 * Decides whether a download link still opens its archive.
 *
 * A link works while the archive has not expired, on the shop it was made for, and while the
 * connection that asked for it is still valid: revoking a connection in the back office also
 * closes the links it obtained. Every answer is the same "not found" so that a link cannot be
 * probed; each download is written to the audit log.
 */
class ExportDownload
{
    public const AUDIT_TOOL = 'export.download';

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $now;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $now
     */
    public function __construct(
        private readonly ExportStore $store,
        private readonly TokenRepository $tokens,
        private readonly AuditLogRepository $auditLog,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    /**
     * @return array{export: StoredExport, path: string}|null null when the link does not (or no longer) open anything
     */
    public function resolve(string $id, int $idShop, string $clientIp): ?array
    {
        $export = $this->store->find($id);
        if (null === $export || $export->idShop !== $idShop) {
            return null;
        }
        $now = ($this->now)();
        $token = $this->tokens->findById($export->idToken);
        if ($export->isExpired($now) || null === $token || !$token->isUsable($now) || $token->idShop !== $idShop) {
            return null;
        }

        $this->auditLog->add(new AuditEntry(
            $token->id,
            $token->idEmployee,
            $idShop,
            self::AUDIT_TOOL,
            AuditEntry::STATUS_OK,
            null,
            (string) json_encode(['file' => $export->fileName, 'size' => $export->size]),
            0,
            '' === $clientIp ? null : $clientIp
        ));

        return ['export' => $export, 'path' => $this->store->path($export)];
    }
}
