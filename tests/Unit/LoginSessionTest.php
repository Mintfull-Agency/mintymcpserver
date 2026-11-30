<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\OAuth\LoginSession;
use PHPUnit\Framework\TestCase;

final class LoginSessionTest extends TestCase
{
    private const SECRET = 'test-secret';

    public function testEmployeeFor_AfterLogin_ReturnsEmployeeForTheSameRequestOnly(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $session->logIn(7, 'fingerprint-a');
        $restored = new LoginSession(self::SECRET, $session->cookieValue(), 1100);

        self::assertSame(7, $restored->employeeFor('fingerprint-a'));
        self::assertNull($restored->employeeFor('fingerprint-b'));
    }

    public function testEmployeeFor_AfterTenMinutes_ReturnsNull(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $session->logIn(7, 'fingerprint');

        self::assertNull((new LoginSession(self::SECRET, $session->cookieValue(), 1000 + LoginSession::LOGIN_TTL_SECONDS))->employeeFor('fingerprint'));
    }

    public function testCookie_TamperedOrSignedWithAnotherKey_IsIgnored(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $session->logIn(7, 'fingerprint');
        [$payload, $signature] = explode('.', $session->cookieValue());
        $forgedPayload = rtrim(strtr(base64_encode((string) json_encode(['nonce' => 'x', 'id_employee' => 1, 'fingerprint' => 'fingerprint', 'expires' => 9999])), '+/', '-_'), '=');

        self::assertNull((new LoginSession(self::SECRET, $forgedPayload . '.' . $signature, 1000))->employeeFor('fingerprint'));
        self::assertNull((new LoginSession('other-secret', $payload . '.' . $signature, 1000))->employeeFor('fingerprint'));
    }

    public function testCsrfToken_RoundTrip_IsValidOnlyWithTheSameCookie(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $token = $session->csrfToken();
        $restored = new LoginSession(self::SECRET, $session->cookieValue(), 1000);

        self::assertTrue($restored->isValidCsrfToken($token));
        self::assertFalse((new LoginSession(self::SECRET, null, 1000))->isValidCsrfToken($token));
        self::assertFalse($restored->isValidCsrfToken(''));
    }

    public function testLogIn_RenewsTheNonce_SoAPreLoginCsrfTokenDies(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $before = $session->csrfToken();
        $session->logIn(7, 'fingerprint');

        self::assertFalse($session->isValidCsrfToken($before));
    }

    public function testPendingVerification_AfterThePassword_KeepsTheEmployeeOutUntilTheCode(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $session->startVerification(7, 'fingerprint', 'challenge-a');
        $restored = new LoginSession(self::SECRET, $session->cookieValue(), 1100);

        self::assertSame(['id_employee' => 7, 'challenge' => 'challenge-a'], $restored->pendingVerification('fingerprint'));
        self::assertNull($restored->employeeFor('fingerprint'));
        self::assertNull($restored->pendingVerification('other-request'));
    }

    public function testPendingVerification_AfterTenMinutes_ReturnsNull(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $session->startVerification(7, 'fingerprint', 'challenge-a');

        self::assertNull((new LoginSession(self::SECRET, $session->cookieValue(), 1000 + LoginSession::LOGIN_TTL_SECONDS))->pendingVerification('fingerprint'));
    }

    public function testLogIn_AfterTheCode_EndsThePendingStage(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $session->startVerification(7, 'fingerprint', 'challenge-a');
        $session->logIn(7, 'fingerprint');

        self::assertNull($session->pendingVerification('fingerprint'));
        self::assertSame(7, $session->employeeFor('fingerprint'));
    }

    public function testStartVerification_RenewsTheNonce_AndLogOutForgetsTheChallenge(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $before = $session->csrfToken();
        $session->startVerification(7, 'fingerprint', 'challenge-a');
        self::assertFalse($session->isValidCsrfToken($before));

        $session->logOut();
        self::assertNull($session->pendingVerification('fingerprint'));
    }

    public function testCookie_WrittenBeforeTheEmailCode_StillLogsIn(): void
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode(['nonce' => 'n', 'id_employee' => 7, 'fingerprint' => 'fingerprint', 'expires' => 2000])), '+/', '-_'), '=');
        $session = new LoginSession(self::SECRET, $payload . '.' . hash_hmac('sha256', $payload, self::SECRET), 1000);

        self::assertSame(7, $session->employeeFor('fingerprint'));
        self::assertNull($session->pendingVerification('fingerprint'));
    }

    public function testCookieValue_PendingStage_NeverHoldsTheCode(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $session->startVerification(7, 'fingerprint', 'challenge-a');
        [$payload] = explode('.', $session->cookieValue());
        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

        self::assertIsArray($data);
        $keys = array_keys($data);
        sort($keys);
        self::assertSame(['challenge', 'expires', 'fingerprint', 'id_employee', 'nonce', 'pending'], $keys);
        self::assertSame('challenge-a', $data['challenge']);
    }

    public function testStartVerification_AgainAfterANewCode_KeepsTheCodeStepForTheLifetimeOfTheNewCode(): void
    {
        $session = new LoginSession(self::SECRET, null, 1000);
        $session->startVerification(7, 'fingerprint', 'challenge');
        // A new code asked 9 minutes later (what the authorize page does after a resend).
        $resent = new LoginSession(self::SECRET, $session->cookieValue(), 1540);
        $resent->startVerification(7, 'fingerprint', 'challenge');

        $later = new LoginSession(self::SECRET, $resent->cookieValue(), 1000 + LoginSession::LOGIN_TTL_SECONDS + 300);

        self::assertSame(['id_employee' => 7, 'challenge' => 'challenge'], $later->pendingVerification('fingerprint'));
        self::assertNull((new LoginSession(self::SECRET, $session->cookieValue(), 1000 + LoginSession::LOGIN_TTL_SECONDS + 300))->pendingVerification('fingerprint'));
    }
}
