<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\OAuth\EmailCodeVerifier;
use Mintfull\MintyMcpServer\OAuth\LoginCodeMailer;
use Mintfull\MintyMcpServer\OAuth\LoginFailedException;
use Mintfull\MintyMcpServer\OAuth\LoginThrottle;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailCodeVerifierTest extends TestCase
{
    private const SECRET = 'test-secret';
    private const SHOP = 1;
    private const IP = '203.0.113.7';

    private int $now = 1_800_000_000;
    private InMemoryLoginCodeRepository $codes;
    /** @var list<string> codes the mailer was asked to send */
    private array $mailed = [];
    private bool $mailWorks = true;
    /** @var list<AuditEntry> */
    private array $audit = [];
    private bool $blocked = false;

    protected function setUp(): void
    {
        $this->codes = new InMemoryLoginCodeRepository();
    }

    private function verifier(): EmailCodeVerifier
    {
        $mailer = $this->createMock(LoginCodeMailer::class);
        $mailer->method('send')->willReturnCallback(function (string $to, string $name, string $code): bool {
            $this->mailed[] = $code;

            return $this->mailWorks;
        });
        $throttle = $this->createMock(LoginThrottle::class);
        $throttle->method('isLoginBlocked')->willReturnCallback(fn (): bool => $this->blocked);
        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->method('add')->willReturnCallback(function (AuditEntry $entry): void {
            $this->audit[] = $entry;
        });

        return new EmailCodeVerifier($this->codes, $mailer, $throttle, $auditLog, self::SECRET, fn (): int => $this->now);
    }

    private static function employee(int $id = 7): \Employee
    {
        $employee = new class () extends \Employee {
            public string $email = 'jane@shop.fr';
        };
        $employee->id = $id;

        return $employee;
    }

    private function lastCode(): string
    {
        return $this->mailed[array_key_last($this->mailed)];
    }

    private function wrongCode(): string
    {
        return '000000' === $this->lastCode() ? '111111' : '000000';
    }

    /**
     * @param callable(): void $call
     */
    private static function failure(callable $call): LoginFailedException
    {
        try {
            $call();
        } catch (LoginFailedException $e) {
            return $e;
        }
        self::fail('Expected the login to be refused');
    }

    public function testGenerateCode_ManyDraws_AreAlwaysSixDigits(): void
    {
        for ($i = 0; $i < 300; ++$i) {
            self::assertMatchesRegularExpression('/^\d{6}$/', EmailCodeVerifier::generateCode());
        }
    }

    public function testHash_SameCode_DependsOnTheSecretAndTheLogin(): void
    {
        $verifier = $this->verifier();
        $hash = $verifier->hash('challenge-a', '123456');

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        self::assertNotSame($hash, $verifier->hash('challenge-b', '123456'));
        self::assertNotSame($hash, hash('sha256', 'challenge-a|123456'));
        self::assertStringNotContainsString('123456', $hash);
    }

    public function testStart_RightPassword_StoresOnlyAKeyedHashAndMailsTheCode(): void
    {
        $challenge = $this->verifier()->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        $row = $this->codes->findByChallenge(EmailCodeVerifier::challengeHash($challenge));

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $challenge);
        self::assertCount(1, $this->mailed);
        self::assertNotNull($row);
        self::assertSame($this->verifier()->hash($challenge, $this->lastCode()), $row->codeHash);
        self::assertSame($this->now + EmailCodeVerifier::CODE_TTL_SECONDS, $row->expiresAt);
        self::assertStringNotContainsString($this->lastCode(), (string) json_encode($this->codes->rows));
        self::assertSame(LoginThrottle::TOOL_LOGIN, $this->audit[0]->tool);
        self::assertStringNotContainsString($this->lastCode(), (string) json_encode($this->audit));
    }

    public function testStart_MailCannotBeSent_RefusesAndForgetsTheCode(): void
    {
        $this->mailWorks = false;

        $e = self::failure(fn () => $this->verifier()->start(self::employee(), self::SHOP, self::IP, 1, 'Subject'));

        self::assertTrue($e->restart);
        self::assertStringContainsString('could not be sent', $e->getMessage());
        self::assertSame([], $this->codes->rows);
        self::assertSame(AuditEntry::STATUS_ERROR, $this->audit[0]->status);
    }

    public function testStart_TooManyCodesForTheEmployee_RefusesWithoutMailing(): void
    {
        for ($i = 0; $i < EmailCodeVerifier::MAX_SENDS_PER_EMPLOYEE; ++$i) {
            $this->verifier()->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        }

        $e = self::failure(fn () => $this->verifier()->start(self::employee(), self::SHOP, self::IP, 1, 'Subject'));

        self::assertTrue($e->restart);
        self::assertCount(EmailCodeVerifier::MAX_SENDS_PER_EMPLOYEE, $this->mailed);
        self::assertSame(AuditEntry::STATUS_RATE_LIMITED, $this->audit[array_key_last($this->audit)]->status);
    }

    public function testVerify_RightCode_PassesOnceOnly(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');

        $verifier->verify($challenge, 7, $this->lastCode(), self::SHOP, self::IP);
        self::assertSame(AuditEntry::STATUS_OK, $this->audit[array_key_last($this->audit)]->status);

        $e = self::failure(fn () => $verifier->verify($challenge, 7, $this->lastCode(), self::SHOP, self::IP));
        self::assertTrue($e->restart);
    }

    public function testVerify_CodeTypedWithSpaces_IsAccepted(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        $code = $this->lastCode();

        $verifier->verify($challenge, 7, substr($code, 0, 3) . ' ' . substr($code, 3), self::SHOP, self::IP);

        self::assertTrue($this->codes->rows[1]['verified']);
    }

    public function testVerify_WrongCodes_CountDownThenSpendTheCode(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');

        for ($i = 1; $i < EmailCodeVerifier::MAX_ATTEMPTS; ++$i) {
            $e = self::failure(fn () => $verifier->verify($challenge, 7, $this->wrongCode(), self::SHOP, self::IP));
            self::assertSame(['%count%' => EmailCodeVerifier::MAX_ATTEMPTS - $i], $e->parameters);
            self::assertFalse($e->restart);
        }
        $last = self::failure(fn () => $verifier->verify($challenge, 7, $this->wrongCode(), self::SHOP, self::IP));
        self::assertSame('Too many wrong codes. Ask for a new one.', $last->getMessage());

        // Even the right code no longer works.
        $after = self::failure(fn () => $verifier->verify($challenge, 7, $this->lastCode(), self::SHOP, self::IP));
        self::assertSame('Too many wrong codes. Ask for a new one.', $after->getMessage());

        $denied = array_filter($this->audit, static fn (AuditEntry $entry): bool => AuditEntry::STATUS_DENIED === $entry->status);
        self::assertCount(EmailCodeVerifier::MAX_ATTEMPTS, $denied);
        foreach ($denied as $entry) {
            // Counted in the lock-out of the account, like a wrong password.
            self::assertSame('employee:7', $entry->arguments);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'letters' => ['abcdef'];
        yield 'too short' => ['12345'];
        yield 'too long' => ['1234567'];
    }

    #[DataProvider('malformedProvider')]
    public function testVerify_MalformedCode_IsAWrongAttempt(string $typed): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');

        $e = self::failure(fn () => $verifier->verify($challenge, 7, $typed, self::SHOP, self::IP));

        self::assertSame(['%count%' => EmailCodeVerifier::MAX_ATTEMPTS - 1], $e->parameters);
    }

    public function testVerify_AfterTenMinutes_AsksForANewCode(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        $this->now += EmailCodeVerifier::CODE_TTL_SECONDS;

        $e = self::failure(fn () => $verifier->verify($challenge, 7, $this->lastCode(), self::SHOP, self::IP));

        self::assertSame('This code has expired. Ask for a new one.', $e->getMessage());
        self::assertSame(0, $this->codes->rows[1]['attempts']);
    }

    /**
     * @return iterable<string, array{string, int, int}>
     */
    public static function foreignLoginProvider(): iterable
    {
        yield 'unknown challenge' => ['other-challenge', 7, self::SHOP];
        yield 'another employee' => ['', 8, self::SHOP];
        yield 'another shop' => ['', 7, 2];
    }

    #[DataProvider('foreignLoginProvider')]
    public function testVerify_CodeOfAnotherLogin_IsRefused(string $challengeOverride, int $idEmployee, int $idShop): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');

        $e = self::failure(fn () => $verifier->verify('' === $challengeOverride ? $challenge : $challengeOverride, $idEmployee, $this->lastCode(), $idShop, self::IP));

        self::assertTrue($e->restart);
        self::assertFalse($this->codes->rows[1]['verified']);
    }

    public function testVerify_AccountLockedOut_RefusesBeforeLookingAtTheCode(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        $this->blocked = true;

        $e = self::failure(fn () => $verifier->verify($challenge, 7, $this->lastCode(), self::SHOP, self::IP));

        self::assertTrue($e->restart);
        self::assertSame(0, $this->codes->rows[1]['attempts']);
        self::assertSame(AuditEntry::STATUS_RATE_LIMITED, $this->audit[array_key_last($this->audit)]->status);
    }

    public function testResend_TooSoon_AsksToWait(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        $this->now += 10;

        $e = self::failure(fn () => $verifier->resend($challenge, self::employee(), self::SHOP, self::IP, 1, 'Subject'));

        self::assertSame(['%seconds%' => EmailCodeVerifier::RESEND_WAIT_SECONDS - 10], $e->parameters);
        self::assertCount(1, $this->mailed);
    }

    public function testResend_AfterTheWait_ReplacesTheCodeAndResetsTheAttempts(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        $first = $this->lastCode();
        self::failure(fn () => $verifier->verify($challenge, 7, $this->wrongCode(), self::SHOP, self::IP));
        $this->now += EmailCodeVerifier::RESEND_WAIT_SECONDS;

        $verifier->resend($challenge, self::employee(), self::SHOP, self::IP, 1, 'Subject');
        $second = $this->lastCode();

        self::assertCount(2, $this->mailed);
        self::assertSame(0, $this->codes->rows[1]['attempts']);
        if ($first !== $second) {
            self::failure(fn () => $verifier->verify($challenge, 7, $first, self::SHOP, self::IP));
        }
        $verifier->verify($challenge, 7, $second, self::SHOP, self::IP);
        self::assertTrue($this->codes->rows[1]['verified']);
    }

    public function testResend_ThirdTimeUsed_EndsTheLogin(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        for ($i = 1; $i < EmailCodeVerifier::MAX_SENDS_PER_LOGIN; ++$i) {
            $this->now += EmailCodeVerifier::RESEND_WAIT_SECONDS;
            $verifier->resend($challenge, self::employee(), self::SHOP, self::IP, 1, 'Subject');
        }
        $this->now += EmailCodeVerifier::RESEND_WAIT_SECONDS;

        $e = self::failure(fn () => $verifier->resend($challenge, self::employee(), self::SHOP, self::IP, 1, 'Subject'));

        self::assertTrue($e->restart);
        self::assertCount(EmailCodeVerifier::MAX_SENDS_PER_LOGIN, $this->mailed);
    }

    public function testResend_MailFails_EndsTheLogin(): void
    {
        $verifier = $this->verifier();
        $challenge = $verifier->start(self::employee(), self::SHOP, self::IP, 1, 'Subject');
        $this->now += EmailCodeVerifier::RESEND_WAIT_SECONDS;
        $this->mailWorks = false;

        $e = self::failure(fn () => $verifier->resend($challenge, self::employee(), self::SHOP, self::IP, 1, 'Subject'));

        self::assertTrue($e->restart);
        self::assertSame([], $this->codes->rows);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function maskProvider(): iterable
    {
        yield 'usual address' => ['jane@shop.fr', 'j•••@shop.fr'];
        yield 'accented' => ['élise@boutique.fr', 'é•••@boutique.fr'];
        yield 'no at sign' => ['jane', '•••'];
        yield 'empty local part' => ['@shop.fr', '•••'];
    }

    #[DataProvider('maskProvider')]
    public function testMaskEmail_Address_ShowsOnlyTheFirstLetterAndTheDomain(string $email, string $masked): void
    {
        self::assertSame($masked, EmailCodeVerifier::maskEmail($email));
    }
}
