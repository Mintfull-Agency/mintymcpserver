<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Mcp\Confirmation;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Mcp\Confirmation\ConfirmationRefusal;
use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmation;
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
