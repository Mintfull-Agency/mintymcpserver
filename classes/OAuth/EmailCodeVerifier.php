<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;

/**
 * Second step of the OAuth login: after the right password, a 6-digit code is e-mailed to the
 * employee and must be typed on the page.
 *
 * Six digits are few, hence the limits: a code lives 10 minutes and survives 5 wrong entries, a
 * wrong entry also counts in the login lock-out of the account (LoginThrottle), a new code can be
 * asked 30 seconds after the previous one and 3 times per login, and an employee receives at most
 * 6 codes per quarter of an hour. The code is kept as an HMAC keyed from _COOKIE_KEY_ and bound
 * to the random challenge of the login cookie: never in clear, in the database, the logs or the
 * cookie. Every step is in the audit log (oauth.login), without the code.
 */
class EmailCodeVerifier
{
    public const CODE_TTL_SECONDS = 600;
    public const MAX_ATTEMPTS = 5;
    public const RESEND_WAIT_SECONDS = 30;
    public const MAX_SENDS_PER_LOGIN = 3;
    public const MAX_SENDS_PER_EMPLOYEE = 6;
    private const SENDS_WINDOW_SECONDS = 900;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param string $secret server-side key (see secretFromShop())
     * @param (\Closure(): int)|null $clock current Unix time, for the tests
     */
    public function __construct(
        private readonly LoginCodeRepository $codes,
        private readonly LoginCodeMailer $mailer,
        private readonly LoginThrottle $throttle,
        private readonly AuditLogRepository $auditLog,
        #[\SensitiveParameter] private readonly string $secret,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public static function secretFromShop(): string
    {
        $key = defined('_COOKIE_KEY_') ? (string) constant('_COOKIE_KEY_') : '';
        if ('' === $key) {
            throw new \RuntimeException('_COOKIE_KEY_ is not defined.');
        }

        return hash_hmac('sha256', 'mintymcpserver-login-code', $key);
    }

    public static function generateCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /**
     * What is stored of a code: an HMAC bound to the login it was sent for.
     */
    public function hash(string $challenge, #[\SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', $challenge . '|' . $code, $this->secret);
    }

    public static function challengeHash(string $challenge): string
    {
        return hash('sha256', $challenge);
    }

    /**
     * j•••@shop.fr: enough for the employee to recognise the address, not enough to learn it from the page.
     */
    public static function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        if (false === $at || 0 === $at) {
            return '•••';
        }

        return mb_substr($email, 0, 1) . '•••' . substr($email, $at);
    }

    /**
     * Sends the first code of a login.
     *
     * @return string the random challenge to keep in the login cookie
     *
     * @throws LoginFailedException
     */
    public function start(\Employee $employee, int $idShop, string $ip, int $idLang, string $subject): string
    {
        $idEmployee = (int) $employee->id;
        $now = ($this->clock)();
        $this->assertEmployeeBudget($idEmployee, $idShop, $ip, $now);

        $challenge = bin2hex(random_bytes(32));
        $code = self::generateCode();
        $id = $this->codes->create(self::challengeHash($challenge), $this->hash($challenge, $code), $idEmployee, $idShop, $now + self::CODE_TTL_SECONDS, $now);
        $this->deliver($id, $employee, $code, $idShop, $ip, $idLang, $subject, 'Verification code sent by e-mail');

        if (1 === random_int(1, 20)) {
            $this->codes->purgeExpired($now);
        }

        return $challenge;
    }

    /**
     * Sends a new code for the same login: the previous one stops working.
     *
     * @throws LoginFailedException
     */
    public function resend(string $challenge, \Employee $employee, int $idShop, string $ip, int $idLang, string $subject): void
    {
        $idEmployee = (int) $employee->id;
        $now = ($this->clock)();
        $row = $this->codes->findByChallenge(self::challengeHash($challenge));
        if (null === $row || $row->verified || $row->idEmployee !== $idEmployee || $row->idShop !== $idShop) {
            throw new LoginFailedException('Your session has expired. Please log in again.', [], true);
        }
        if ($row->sends >= self::MAX_SENDS_PER_LOGIN) {
            $this->audit($idShop, $ip, $idEmployee, AuditEntry::STATUS_RATE_LIMITED, 'New verification code refused: too many codes for this login', null);

            throw new LoginFailedException('No more codes can be sent for this login. Log in again to receive a new one.', [], true);
        }
        $wait = $row->lastSentAt + self::RESEND_WAIT_SECONDS - $now;
        if ($wait > 0) {
            throw new LoginFailedException('Wait %seconds% seconds before asking for a new code.', ['%seconds%' => $wait]);
        }
        $this->assertEmployeeBudget($idEmployee, $idShop, $ip, $now);

        $code = self::generateCode();
        if (!$this->codes->replaceCode($row->id, $this->hash($challenge, $code), $now + self::CODE_TTL_SECONDS, $now)) {
            throw new LoginFailedException('Your session has expired. Please log in again.', [], true);
        }
        $this->deliver($row->id, $employee, $code, $idShop, $ip, $idLang, $subject, 'New verification code sent by e-mail');
    }

    /**
     * Checks the code typed by the employee. Returns normally only for the right code, once.
     *
     * @throws LoginFailedException
     */
    public function verify(string $challenge, int $idEmployee, #[\SensitiveParameter] string $code, int $idShop, string $ip): void
    {
        $accountKey = LoginThrottle::accountKey('', $idEmployee);
        if ($this->throttle->isLoginBlocked($accountKey, $ip)) {
            $this->audit($idShop, $ip, $idEmployee, AuditEntry::STATUS_RATE_LIMITED, 'Verification code refused: login blocked after repeated failures', $accountKey);

            throw new LoginFailedException('Too many failed attempts. Wait %minutes% minutes, then try again.', ['%minutes%' => LoginThrottle::lockMinutes()], true);
        }

        $now = ($this->clock)();
        $row = $this->codes->findByChallenge(self::challengeHash($challenge));
        if (null === $row || $row->verified || $row->idEmployee !== $idEmployee || $row->idShop !== $idShop) {
            throw new LoginFailedException('Your session has expired. Please log in again.', [], true);
        }
        if ($row->expiresAt <= $now) {
            $this->audit($idShop, $ip, $idEmployee, AuditEntry::STATUS_INVALID, 'Expired verification code', null);

            throw new LoginFailedException('This code has expired. Ask for a new one.');
        }
        if ($row->attempts >= self::MAX_ATTEMPTS || !$this->codes->registerAttempt($row->id, self::MAX_ATTEMPTS)) {
            throw new LoginFailedException('Too many wrong codes. Ask for a new one.');
        }

        $code = (string) preg_replace('/\s+/', '', $code);
        // Constant-time comparison first, whatever was typed.
        $matches = hash_equals($row->codeHash, $this->hash($challenge, $code));
        if (!$matches || 1 !== preg_match('/^\d{6}$/', $code)) {
            $this->audit($idShop, $ip, $idEmployee, AuditEntry::STATUS_DENIED, 'Wrong verification code', $accountKey);
            $left = self::MAX_ATTEMPTS - $row->attempts - 1;

            throw $left > 0
                ? new LoginFailedException('Wrong code. Attempts left: %count%.', ['%count%' => $left])
                : new LoginFailedException('Too many wrong codes. Ask for a new one.');
        }

        if (!$this->codes->markVerified($row->id, $now)) {
            throw new LoginFailedException('Your session has expired. Please log in again.', [], true);
        }
        $this->audit($idShop, $ip, $idEmployee, AuditEntry::STATUS_OK, 'Logged in (password and e-mail code)', null);
    }

    /**
     * @throws LoginFailedException
     */
    private function assertEmployeeBudget(int $idEmployee, int $idShop, string $ip, int $now): void
    {
        if ($this->codes->countSentSince($idEmployee, $now - self::SENDS_WINDOW_SECONDS) >= self::MAX_SENDS_PER_EMPLOYEE) {
            $this->audit($idShop, $ip, $idEmployee, AuditEntry::STATUS_RATE_LIMITED, 'Verification code refused: too many codes sent to this employee', null);

            throw new LoginFailedException('Too many codes were sent to your e-mail. Wait %minutes% minutes, then try again.', ['%minutes%' => (int) (self::SENDS_WINDOW_SECONDS / 60)], true);
        }
    }

    /**
     * @throws LoginFailedException when the e-mail cannot be sent: nothing else lets the login go on
     */
    private function deliver(int $id, \Employee $employee, #[\SensitiveParameter] string $code, int $idShop, string $ip, int $idLang, string $subject, string $message): void
    {
        $sent = $this->mailer->send(
            (string) $employee->email,
            trim($employee->firstname . ' ' . $employee->lastname),
            $code,
            (int) (self::CODE_TTL_SECONDS / 60),
            $idLang,
            $idShop,
            $subject
        );

        if (!$sent) {
            $this->codes->delete($id);
            $this->audit($idShop, $ip, (int) $employee->id, AuditEntry::STATUS_ERROR, 'Verification code could not be sent by e-mail', null);

            throw new LoginFailedException('The verification code could not be sent by e-mail, so the connection cannot go on. Ask a super administrator to check the e-mail settings of the shop (Advanced Parameters > E-mail), then try again.', [], true);
        }

        $this->audit($idShop, $ip, (int) $employee->id, AuditEntry::STATUS_OK, $message, null);
    }

    private function audit(int $idShop, string $ip, int $idEmployee, string $status, string $message, ?string $accountKey): void
    {
        $this->auditLog->add(new AuditEntry(null, $idEmployee, $idShop, LoginThrottle::TOOL_LOGIN, $status, $message, $accountKey, 0, $ip));
    }
}
