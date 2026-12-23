<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Http;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Export\ExportStore;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\Http\McpHttpHandler;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\TokenAuthenticator;
use PHPUnit\Framework\TestCase;

final class McpHttpHandlerPurgeTest extends TestCase
{
    public function testPurge_AuditLogPurgeFails_StillPurgesTheExportsAndTheHistory(): void
    {
        $exports = $this->createMock(ExportStore::class);
        $exports->expects(self::once())->method('purgeExpired');
        $audit = $this->createStub(AuditLogRepository::class);
        $audit->method('purgeOlderThan')->willThrowException(new \RuntimeException('table locked'));
        $changes = $this->createMock(ChangeStore::class);
        $changes->expects(self::once())->method('purgeOld');

        $this->handler($exports, $audit, $changes)->purge();
    }

    public function testPurge_ExportFolderFails_StillPurgesTheAuditLog(): void
    {
        $exports = $this->createStub(ExportStore::class);
        $exports->method('purgeExpired')->willThrowException(new \RuntimeException('folder not readable'));
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::once())->method('purgeOlderThan');

        $this->handler($exports, $audit)->purge();
    }

    private function handler(ExportStore $exports, AuditLogRepository $audit, ?ChangeStore $changes = null): McpHttpHandler
    {
        $settings = $this->createStub(ModuleSettings::class);
        $settings->method('logRetentionDays')->willReturn(90);

        return new McpHttpHandler(
            $this->createStub(TokenAuthenticator::class),
            static fn () => throw new \LogicException('not used'),
            $audit,
            $settings,
            $this->createStub(ModuleLogger::class),
            $changes ?? $this->createStub(ChangeStore::class),
            $exports
        );
    }
}
