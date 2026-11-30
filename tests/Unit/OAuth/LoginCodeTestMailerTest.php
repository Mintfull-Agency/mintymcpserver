<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\OAuth;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\OAuth\LoginCodeMailer;
use Mintfull\MintyMcpServer\OAuth\LoginCodeTestMailer;
use Mintfull\MintyMcpServer\OAuth\TestMailResult;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LoginCodeTestMailerTest extends TestCase
{
    private const SHOP = 1;

    /** @var list<array<int, mixed>> arguments of each LoginCodeMailer::send() call */
    private array $sent = [];
    /** @var list<AuditEntry> */
    private array $audit = [];
    /** @var list<array{string, int, int, list<string>}> */
    private array $counted = [];
    private int $recentAttempts = 0;
    private bool $mailsOn = true;
    private bool $mailWorks = true;

    private function testMailer(): LoginCodeTestMailer
    {
        $mailer = $this->createMock(LoginCodeMailer::class);
        $mailer->method('canSend')->willReturnCallback(fn (): bool => $this->mailsOn);
        $mailer->method('send')->willReturnCallback(function (mixed ...$arguments): bool {
            $this->sent[] = $arguments;

            return $this->mailWorks;
        });
        $auditLog = $this->createMock(AuditLogRepository::class);
        $auditLog->method('add')->willReturnCallback(function (AuditEntry $entry): void {
            $this->audit[] = $entry;
        });
        $auditLog->method('countRecentForEmployee')->willReturnCallback(function (string $tool, int $idEmployee, int $seconds, array $statuses): int {
            $this->counted[] = [$tool, $idEmployee, $seconds, $statuses];

            return $this->recentAttempts;
        });

        return new LoginCodeTestMailer($mailer, $auditLog);
    }

    private static function employee(string $email = 'jane@shop.fr'): \Employee
    {
        $employee = new class () extends \Employee {
            public string $email = '';
        };
        $employee->id = 7;
        $employee->firstname = 'Jane';
        $employee->lastname = 'Doe';
        $employee->email = $email;

        return $employee;
    }

    private function send(?\Employee $employee = null): TestMailResult
    {
        return $this->testMailer()->send($employee ?? self::employee(), self::SHOP, 2, '[Test] Your code', 'This is a test.', '203.0.113.7');
    }

    public function testSend_MailWorks_SendsTheSampleCodeToTheEmployeeOwnAddress(): void
    {
        self::assertSame(TestMailResult::SENT, $this->send());

        self::assertCount(1, $this->sent);
        [$to, $name, $code, $minutes, $idLang, $idShop, $subject, $notice] = $this->sent[0];
        self::assertSame('jane@shop.fr', $to);
        self::assertSame('Jane Doe', $name);
        self::assertSame(LoginCodeTestMailer::SAMPLE_CODE, $code);
        self::assertSame(10, $minutes);
        self::assertSame([2, self::SHOP, '[Test] Your code', 'This is a test.'], [$idLang, $idShop, $subject, $notice]);
    }

    public function testSend_AnyAttempt_CountsOnlyTheEmailsSentThisMinuteByThisEmployee(): void
    {
        $this->send();

        // A failed or refused attempt must not block the next one ("a test e-mail was sent" would be false).
        self::assertSame([[LoginCodeTestMailer::TOOL, 7, 60, [AuditEntry::STATUS_OK]]], $this->counted);
    }

    public function testSend_AlreadySentThisMinute_RefusedWithoutSending(): void
    {
        $this->recentAttempts = 1;

        self::assertSame(TestMailResult::TOO_SOON, $this->send());
        self::assertSame([], $this->sent);
        self::assertSame(AuditEntry::STATUS_RATE_LIMITED, $this->audit[0]->status);
    }

    public function testSend_MailsSwitchedOff_ReportedWithoutSending(): void
    {
        $this->mailsOn = false;

        self::assertSame(TestMailResult::MAILS_DISABLED, $this->send());
        self::assertSame([], $this->sent);
        self::assertSame(AuditEntry::STATUS_ERROR, $this->audit[0]->status);
    }

    public function testSend_MailServerFails_ReportedAsFailed(): void
    {
        $this->mailWorks = false;

        self::assertSame(TestMailResult::FAILED, $this->send());
        self::assertFalse(TestMailResult::FAILED->isSent());
        self::assertSame(AuditEntry::STATUS_ERROR, $this->audit[0]->status);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidAddresses(): iterable
    {
        yield 'empty' => [''];
        yield 'not an address' => ['jane'];
        yield 'header injection' => ["jane@shop.fr\r\nBcc: someone@evil.example"];
    }

    #[DataProvider('provideInvalidAddresses')]
    public function testSend_AccountWithoutValidAddress_NothingSent(string $email): void
    {
        self::assertSame(TestMailResult::NO_ADDRESS, $this->send(self::employee($email)));
        self::assertSame([], $this->sent);
    }

    /**
     * @return iterable<string, array{bool, bool, int}>
     */
    public static function provideOutcomes(): iterable
    {
        yield 'sent' => [true, true, 0];
        yield 'failed' => [true, false, 0];
        yield 'mails off' => [false, true, 0];
        yield 'too soon' => [true, true, 1];
    }

    #[DataProvider('provideOutcomes')]
    public function testSend_AnyOutcome_OneAuditEntryWithoutTheAddress(bool $mailsOn, bool $mailWorks, int $recentAttempts): void
    {
        $this->mailsOn = $mailsOn;
        $this->mailWorks = $mailWorks;
        $this->recentAttempts = $recentAttempts;

        $this->send();

        self::assertCount(1, $this->audit);
        $entry = $this->audit[0];
        self::assertSame([LoginCodeTestMailer::TOOL, 7, self::SHOP, null, '203.0.113.7'], [$entry->tool, $entry->idEmployee, $entry->idShop, $entry->arguments, $entry->ip]);
        self::assertStringNotContainsString('jane', (string) $entry->message);
        self::assertStringNotContainsString('@', (string) $entry->message);
    }
}
