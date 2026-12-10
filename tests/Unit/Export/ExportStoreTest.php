<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Export;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Export\ExportDownload;
use Mintfull\MintyMcpServer\Export\ExportStore;
use Mintfull\MintyMcpServer\Export\StoredExport;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\TokenRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExportStoreTest extends TestCase
{
    private string $directory;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mintymcpserver-export-test-' . bin2hex(random_bytes(4)) . '/';
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00');
    }

    protected function tearDown(): void
    {
        $this->store()->removeDirectory();
    }

    public function testSave_WritesTheFilesAndTheManifest_FindableByItsId(): void
    {
        $export = $this->saveOne();

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $export->id);
        self::assertSame('orders-7-9.zip', $export->fileName);
        self::assertEquals($this->now->modify('+3600 seconds'), $export->expiresAt);

        $found = $this->store()->find($export->id);
        self::assertNotNull($found);
        self::assertSame([1, 4], [$found->idShop, $found->idToken]);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->store()->path($found)));
        self::assertSame('%PDF-1.4', $zip->getFromName('R-7/invoice.pdf'));
        self::assertSame(['orders' => [7, 9]], json_decode((string) $zip->getFromName('manifest.json'), true));
        $zip->close();
    }

    public function testSave_FileOnDisk_IsNotNamedAfterThePublicId(): void
    {
        $export = $this->saveOne();

        self::assertStringNotContainsString($export->id, $this->store()->path($export));
        self::assertFileExists($this->directory . '.htaccess');
        self::assertFileExists($this->directory . 'index.php');
    }

    public function testFind_UnknownOrMalformedId_ReturnsNull(): void
    {
        $this->saveOne();

        self::assertNull($this->store()->find(str_repeat('a', 32)));
        self::assertNull($this->store()->find('../../config/settings'));
        self::assertNull($this->store()->find(''));
    }

    public function testPurgeExpired_DeletesOnlyTheExpiredArchives(): void
    {
        $old = $this->saveOne();
        $this->now = $this->now->modify('+50 minutes');
        $recent = $this->saveOne();
        $this->now = $this->now->modify('+20 minutes');

        self::assertSame(1, $this->store()->purgeExpired());
        self::assertNull($this->store()->find($old->id));
        self::assertNotNull($this->store()->find($recent->id));
    }

    public function testSave_LeavesOnlyTheArchiveAndItsMetadata(): void
    {
        $this->saveOne();

        $entries = array_values(array_diff(scandir($this->directory) ?: [], ['.', '..', '.htaccess', 'index.php']));
        self::assertCount(2, $entries);
        self::assertSame(['json', 'zip'], array_map(static fn (string $e): string => pathinfo($e, PATHINFO_EXTENSION), $entries));
    }

    public function testPurgeExpired_UnreadableMetadata_IsKeptWhileAnArchiveCouldStillBeBeingSaved(): void
    {
        // File times are real: the clock of the store follows them here.
        $this->now = new \DateTimeImmutable('@' . time());
        $this->saveOne();
        // Another server is writing this one: empty for now, as a non-atomic write would show it.
        file_put_contents($this->directory . str_repeat('b', 64) . '.json', '');
        touch($this->directory . str_repeat('b', 64) . '.zip');

        self::assertSame(0, $this->store()->purgeExpired());
        self::assertFileExists($this->directory . str_repeat('b', 64) . '.zip');

        $this->now = $this->now->modify('+61 minutes');
        $this->store()->purgeExpired();
        self::assertFileDoesNotExist($this->directory . str_repeat('b', 64) . '.json');
        self::assertFileDoesNotExist($this->directory . str_repeat('b', 64) . '.zip');
    }

    public function testPurgeExpired_StagingFolderOfAnInterruptedExport_IsDeletedOnceStale(): void
    {
        $bundle = $this->store()->newBundle();
        $bundle->add('R-7/invoice.pdf', '%PDF');
        $staging = dirname(array_values($bundle->files())[0]);
        $this->now = new \DateTimeImmutable('@' . time());

        $this->store()->purgeExpired();
        self::assertDirectoryExists($staging);

        $this->now = $this->now->modify('+61 minutes');
        $this->store()->purgeExpired();
        self::assertDirectoryDoesNotExist($staging);
    }

    public function testDownload_ValidLink_ResolvesAndIsAudited(): void
    {
        $export = $this->saveOne();
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::once())->method('add')->with(self::callback(
            static fn (AuditEntry $entry): bool => ExportDownload::AUDIT_TOOL === $entry->tool && 4 === $entry->idToken && 1 === $entry->idShop
        ));

        $found = $this->download($this->token(), $audit)->resolve($export->id, 1, '10.0.0.1');

        self::assertNotNull($found);
        self::assertSame($this->store()->path($export), $found['path']);
    }

    /**
     * @return iterable<string, array{int, ?\DateTimeImmutable, int, string}>
     */
    public static function closedLinks(): iterable
    {
        yield 'other shop' => [2, null, 1, '+0 minutes'];
        yield 'revoked connection' => [1, new \DateTimeImmutable('2026-12-08 09:30:00'), 1, '+0 minutes'];
        yield 'connection of another shop' => [1, null, 3, '+0 minutes'];
        yield 'expired link' => [1, null, 1, '+61 minutes'];
    }

    #[DataProvider('closedLinks')]
    public function testDownload_ClosedLink_ResolvesToNothingAndIsNotAudited(int $idShop, ?\DateTimeImmutable $revokedAt, int $tokenShop, string $later): void
    {
        $export = $this->saveOne();
        $this->now = $this->now->modify($later);
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::never())->method('add');

        self::assertNull($this->download($this->token($revokedAt, $tokenShop), $audit)->resolve($export->id, $idShop, '10.0.0.1'));
    }

    private function saveOne(): StoredExport
    {
        $bundle = $this->store()->newBundle();
        $bundle->add('R-7/invoice.pdf', '%PDF-1.4');

        try {
            return $this->store()->save($bundle, ['orders' => [7, 9]], 1, 4, 'orders-7-9');
        } finally {
            $bundle->discard();
        }
    }

    private function store(): ExportStore
    {
        return new ExportStore($this->directory, fn (): \DateTimeImmutable => $this->now);
    }

    private function token(?\DateTimeImmutable $revokedAt = null, int $idShop = 1): Token
    {
        return new Token(4, 5, $idShop, 'test', 'mcp_test', [], [], null, null, null, $revokedAt, new \DateTimeImmutable('2026-01-01'));
    }

    private function download(Token $token, AuditLogRepository $audit): ExportDownload
    {
        $tokens = $this->createMock(TokenRepository::class);
        $tokens->method('findById')->with(4)->willReturn($token);

        return new ExportDownload($this->store(), $tokens, $audit, fn (): \DateTimeImmutable => $this->now);
    }
}
