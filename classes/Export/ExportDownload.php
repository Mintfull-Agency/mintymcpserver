<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Export;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Exception\AuthenticationException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\TokenAuthenticator;

/**
 * Decides whether a download link still opens its archive.
 *
 * A link works while the archive has not expired, on the shop it was made for, and while the
 * connection that asked for it is still one the MCP server accepts (TokenAuthenticator): what cuts
 * a connection also closes the links it obtained (revocation, MCP switched off, employee disabled
 * or without access to the MCP page...). The rights orders_export_documents asks for are checked again too:
 * the archive holds names and addresses. The allowed IPs of the connection are not checked: they are
 * those of the MCP client, while the link is opened by the browser of the user, often from another
 * address (a hosted assistant calls from its own servers). Every answer is the same "not found" so
 * that a link cannot be probed; each download is written to the audit log, with its IP address.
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
        private readonly TokenAuthenticator $authenticator,
        private readonly ModuleLogger $logger,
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
        if ($export->isExpired(($this->now)())) {
            return null;
        }
        $token = $this->tokens->findById($export->idToken);
        if (null === $token) {
            return null;
        }
        try {
            // The rights of orders_export_documents (OrderExportTools).
            $this->authenticator->assertStillAllowed($token, $idShop, [Capability::ORDERS_READ, Capability::PERSONAL_DATA_READ]);
        } catch (AuthenticationException $e) {
            $this->logger->info('Export download refused, its connection is no longer accepted: ' . $e->getMessage(), ['id_token' => $token->id, 'id_shop' => $idShop]);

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
