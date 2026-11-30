<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;

/**
 * Sends the login code e-mail, with a sample code and a "test" notice, to the employee who asks:
 * the shop owner checks the e-mail settings before an employee is stuck on the login page.
 *
 * Only ever to the address of the employee's own account (never a typed address), at most one
 * e-mail handed to the mail server per minute and per employee, and every attempt is in the audit
 * log without the address. Only sent e-mails count for the minute: after "e-mails switched off" or
 * a mail server failure, the employee fixes the setting and tries again at once.
 */
class LoginCodeTestMailer
{
    public const TOOL = 'oauth.test_email';
    public const WINDOW_SECONDS = 60;
    /** Never a valid code: login codes are random and only live in the database as a hash. */
    public const SAMPLE_CODE = '000000';

    public function __construct(
        private readonly LoginCodeMailer $mailer,
        private readonly AuditLogRepository $auditLog,
    ) {
    }

    public function send(\Employee $employee, int $idShop, int $idLang, string $subject, string $notice, ?string $ip): TestMailResult
    {
        $idEmployee = (int) $employee->id;
        $recentlySent = $this->auditLog->countRecentForEmployee(self::TOOL, $idEmployee, self::WINDOW_SECONDS, [AuditEntry::STATUS_OK]);
        if ($recentlySent > 0) {
            $this->audit($idEmployee, $idShop, AuditEntry::STATUS_RATE_LIMITED, 'Test login code e-mail refused: one per minute', $ip);

            return TestMailResult::TOO_SOON;
        }

        $address = (string) $employee->email;
        if (false === filter_var($address, FILTER_VALIDATE_EMAIL)) {
            $this->audit($idEmployee, $idShop, AuditEntry::STATUS_ERROR, 'Test login code e-mail not sent: the employee account has no valid e-mail address', $ip);

            return TestMailResult::NO_ADDRESS;
        }

        if (!$this->mailer->canSend($idShop)) {
            $this->audit($idEmployee, $idShop, AuditEntry::STATUS_ERROR, 'Test login code e-mail not sent: e-mails are switched off', $ip);

            return TestMailResult::MAILS_DISABLED;
        }

        $sent = $this->mailer->send(
            $address,
            trim($employee->firstname . ' ' . $employee->lastname),
            self::SAMPLE_CODE,
            (int) (EmailCodeVerifier::CODE_TTL_SECONDS / 60),
            $idLang,
            $idShop,
            $subject,
            $notice
        );
        $this->audit(
            $idEmployee,
            $idShop,
            $sent ? AuditEntry::STATUS_OK : AuditEntry::STATUS_ERROR,
            $sent ? 'Test login code e-mail handed to the mail server' : 'Test login code e-mail could not be sent',
            $ip
        );

        return $sent ? TestMailResult::SENT : TestMailResult::FAILED;
    }

    private function audit(int $idEmployee, int $idShop, string $status, string $message, ?string $ip): void
    {
        $this->auditLog->add(new AuditEntry(null, $idEmployee, $idShop, self::TOOL, $status, $message, null, 0, $ip));
    }
}
