<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\Confirmation\ConfirmationRefusal;
use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmation;
use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmationRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WriteConfirmationTest extends TestCase
{
    private const TOOL = 'product_delete';

    private InMemoryWriteConfirmationRepository $repository;

    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->repository = new InMemoryWriteConfirmationRepository();
        $this->now = new \DateTimeImmutable('2026-12-11 10:00:00');
    }

    public function testIssue_StoresOnlyTheHashesAndExpiresInTenMinutes(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3, 'dry_run' => true], self::context());

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $issued->token);
        self::assertEquals($this->now->modify('+600 seconds'), $issued->expiresAt);
        self::assertSame([hash('sha256', $issued->token)], array_keys($this->repository->rows));
        $row = $this->repository->rows[hash('sha256', $issued->token)];
        self::assertSame(WriteConfirmation::argumentsHash(self::TOOL, ['id_product' => 3]), $row['arguments_hash']);
        self::assertSame([1, 5, 9], [$row['id_shop'], $row['id_employee'], $row['id_token']]);
        self::assertSame(1, $this->repository->purges);
    }

    public function testIssue_PurgesExpiredTokens(): void
    {
        $old = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());
        $this->now = $this->now->modify('+11 minutes');

        $this->service()->issue(self::TOOL, ['id_product' => 4], self::context());

        self::assertArrayNotHasKey(hash('sha256', $old->token), $this->repository->rows);
        self::assertCount(1, $this->repository->rows);
    }

    public function testIssue_StorageFails_Throws(): void
    {
        $this->repository->failInsert = true;

        $this->expectException(\RuntimeException::class);
        $this->service()->issue(self::TOOL, [], self::context());
    }

    public function testRedeem_ValidToken_IsAcceptedOnce(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3, 'dry_run' => true], self::context());

        self::assertNull($this->service()->redeem(self::TOOL, ['id_product' => 3, 'dry_run' => false], $issued->token, self::context()));
        self::assertTrue($this->repository->rows[hash('sha256', $issued->token)]['used']);
    }

    public function testRedeem_Replayed_IsRefusedAsUsed(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());
        $this->service()->redeem(self::TOOL, ['id_product' => 3], $issued->token, self::context());

        self::assertSame(ConfirmationRefusal::USED, $this->service()->redeem(self::TOOL, ['id_product' => 3], $issued->token, self::context()));
    }

    public function testRedeem_OtherArguments_IsRefused(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());

        self::assertSame(ConfirmationRefusal::OTHER_ARGUMENTS, $this->service()->redeem(self::TOOL, ['id_product' => 4], $issued->token, self::context()));
        // Not consumed: the right write can still use it.
        self::assertNull($this->service()->redeem(self::TOOL, ['id_product' => 3], $issued->token, self::context()));
    }

    public function testRedeem_OtherTool_IsRefused(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());

        self::assertSame(ConfirmationRefusal::OTHER_TOOL, $this->service()->redeem('category_delete', ['id_product' => 3], $issued->token, self::context()));
    }

    public function testRedeem_Expired_IsRefused(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());
        $this->now = $this->now->modify('+600 seconds');

        self::assertSame(ConfirmationRefusal::EXPIRED, $this->service()->redeem(self::TOOL, ['id_product' => 3], $issued->token, self::context()));
    }

    public function testRedeem_JustBeforeExpiry_IsAccepted(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());
        $this->now = $this->now->modify('+599 seconds');

        self::assertNull($this->service()->redeem(self::TOOL, ['id_product' => 3], $issued->token, self::context()));
    }

    /**
     * @return iterable<string, array{AuthContext}>
     */
    public static function otherConnections(): iterable
    {
        yield 'other connection (token or OAuth grant)' => [self::context(idToken: 10)];
        yield 'other employee' => [self::context(idEmployee: 6)];
        yield 'other shop' => [self::context(idShop: 2)];
    }

    #[DataProvider('otherConnections')]
    public function testRedeem_OtherConnection_IsRefused(AuthContext $other): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());

        self::assertSame(ConfirmationRefusal::OTHER_CONNECTION, $this->service()->redeem(self::TOOL, ['id_product' => 3], $issued->token, $other));
        self::assertFalse($this->repository->rows[hash('sha256', $issued->token)]['used']);
    }

    public function testRedeem_MissingOrUnknownToken_IsRefused(): void
    {
        self::assertSame(ConfirmationRefusal::MISSING, $this->service()->redeem(self::TOOL, [], null, self::context()));
        self::assertSame(ConfirmationRefusal::MISSING, $this->service()->redeem(self::TOOL, [], '  ', self::context()));
        self::assertSame(ConfirmationRefusal::UNKNOWN, $this->service()->redeem(self::TOOL, [], 'deadbeef', self::context()));
    }

    public function testConsume_LostRace_IsRefusedAsUsed(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());
        // Both calls passed verify(); the first consumes the token.
        self::assertNull($this->service()->verify(self::TOOL, ['id_product' => 3], $issued->token, self::context()));
        self::assertNull($this->service()->verify(self::TOOL, ['id_product' => 3], $issued->token, self::context()));

        self::assertNull($this->service()->consume($issued->token, self::context()));
        self::assertSame(ConfirmationRefusal::USED, $this->service()->consume($issued->token, self::context()));
    }

    public function testConsume_UpdateFailsOnAValidToken_Throws(): void
    {
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());
        $this->repository->failMarkUsed = true;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The confirmation token could not be consumed.');

        $this->service()->consume($issued->token, self::context());
    }

    public function testCanonicalArguments_KeyOrderIsIrrelevant(): void
    {
        self::assertSame(
            WriteConfirmation::canonicalArguments(['b' => 1, 'a' => ['y' => 2, 'x' => [3, 1]]]),
            WriteConfirmation::canonicalArguments(['a' => ['x' => [3, 1], 'y' => 2], 'b' => 1])
        );
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3, 'language' => 'fr', 'dry_run' => true], self::context());

        self::assertNull($this->service()->redeem(self::TOOL, ['dry_run' => false, 'language' => 'fr', 'id_product' => 3, 'confirmation_token' => 'x'], $issued->token, self::context()));
    }

    public function testCanonicalArguments_ListOrderTypesAndValuesCount(): void
    {
        self::assertNotSame(WriteConfirmation::canonicalArguments(['ids' => [1, 3]]), WriteConfirmation::canonicalArguments(['ids' => [3, 1]]));
        self::assertNotSame(WriteConfirmation::canonicalArguments(['price' => 1]), WriteConfirmation::canonicalArguments(['price' => 1.0]));
        self::assertNotSame(WriteConfirmation::canonicalArguments(['id' => 1]), WriteConfirmation::canonicalArguments(['id' => '1']));
    }

    public function testCanonicalArguments_ObjectWithNumericKeys_NeverEqualsAList(): void
    {
        // json_decode(..., true) of {"1": "A", "0": "B"} and of ["B", "A"].
        self::assertSame('{"lines":{"0":"B","1":"A"}}', WriteConfirmation::canonicalArguments(['lines' => [1 => 'A', 0 => 'B']]));
        self::assertSame('{"lines":["B","A"]}', WriteConfirmation::canonicalArguments(['lines' => ['B', 'A']]));
    }

    public function testIssueAndRedeem_AcrossADaylightSavingChange_LastTenMinutes(): void
    {
        // Paris goes back from 03:00 CEST to 02:00 CET on 2026-10-25: stored in UTC, the token still lasts 10 minutes.
        $paris = new \DateTimeZone('Europe/Paris');
        $utc = new \DateTimeZone('UTC');
        $db = new \Db();
        $service = new WriteConfirmation(new WriteConfirmationRepository($db), fn (): \DateTimeImmutable => $this->now);
        // 02:55 CEST, before the change (written from UTC: 02:55 local happens twice that night).
        $this->now = (new \DateTimeImmutable('2026-10-25 00:55:00', $utc))->setTimezone($paris);
        $issued = $service->issue(self::TOOL, ['id_product' => 3], self::context());
        $stored = $db->inserted[0]['data'];
        self::assertSame('2026-10-25 01:05:00', $stored['expires_at'], 'UTC, not the local time');
        $db->row = [
            'tool' => $stored['tool'],
            'arguments_hash' => $stored['arguments_hash'],
            'id_shop' => $stored['id_shop'],
            'id_employee' => $stored['id_employee'],
            'id_mintymcpserver_token' => $stored['id_mintymcpserver_token'],
            'used' => 0,
            'expires_at' => $stored['expires_at'],
        ];

        // 9 minutes later: 02:04 CET (01:04 UTC), still valid; 10 minutes later: expired.
        $this->now = (new \DateTimeImmutable('2026-10-25 01:04:00', $utc))->setTimezone($paris);
        self::assertNull($service->verify(self::TOOL, ['id_product' => 3], $issued->token, self::context()));
        $this->now = (new \DateTimeImmutable('2026-10-25 01:05:00', $utc))->setTimezone($paris);
        self::assertSame(ConfirmationRefusal::EXPIRED, $service->verify(self::TOOL, ['id_product' => 3], $issued->token, self::context()));
    }

    public function testIssueAndRedeem_SpringForward_DoesNotExpireAtOnce(): void
    {
        // Paris jumps from 02:00 CET to 03:00 CEST on 2026-03-29.
        $paris = new \DateTimeZone('Europe/Paris');
        $this->now = new \DateTimeImmutable('2026-03-29 01:55:00', $paris);
        $issued = $this->service()->issue(self::TOOL, ['id_product' => 3], self::context());

        $this->now = new \DateTimeImmutable('2026-03-29 03:01:00', $paris);
        self::assertNull($this->service()->verify(self::TOOL, ['id_product' => 3], $issued->token, self::context()));
        self::assertSame('2026-03-29T01:05:00+00:00', $issued->expiresAt->format(\DateTimeInterface::ATOM));
    }

    public function testCanonicalArguments_IgnoresDryRunConfirmationAndTopLevelNulls(): void
    {
        self::assertSame('{"id":3}', WriteConfirmation::canonicalArguments(['dry_run' => false, 'confirmation_token' => 'abc', 'note' => null, 'id' => 3]));
        self::assertSame('{"a":{"b":null}}', WriteConfirmation::canonicalArguments(['a' => ['b' => null]]));
    }

    private function service(): WriteConfirmation
    {
        return new WriteConfirmation($this->repository, fn (): \DateTimeImmutable => $this->now);
    }

    private static function context(int $idShop = 1, int $idEmployee = 5, int $idToken = 9): AuthContext
    {
        return new AuthContext(
            new Token($idToken, $idEmployee, $idShop, 'test', 'mcp_test', [], [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee($idEmployee),
            $idShop,
            1,
            new AccessReport([], []),
            '127.0.0.1'
        );
    }
}
