<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

/**
 * State of the OAuth authorization page, kept in a dedicated signed cookie (HMAC-SHA256 keyed from
 * _COOKIE_KEY_) instead of the visitor cookie of the shop: it never touches a customer session.
 *
 * Before login it only carries a random nonce (CSRF protection of the forms); after a successful
 * login it also carries the employee id, for 10 minutes, bound to one shop, client and redirect URI.
 * When an e-mail code is asked, the right password only leads to a pending stage: the employee id
 * waits in "pending" with the random id of the code sent (never the code, nor its hash), and the
 * employee is logged in once the code is checked.
 */
final class LoginSession
{
    public const COOKIE_NAME = 'mintymcpserver_oauth';
    public const LOGIN_TTL_SECONDS = 600;

    /** @var array{nonce: string, id_employee: int, fingerprint: string, expires: int, pending: int, challenge: string}|null */
    private ?array $state;

    /**
     * @param string $secret server-side secret (derived from _COOKIE_KEY_)
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $secret,
        ?string $cookieValue,
        private readonly int $now,
    ) {
        $this->state = $this->decode($cookieValue);
    }

    public static function secretFromShop(): string
    {
        $key = defined('_COOKIE_KEY_') ? (string) constant('_COOKIE_KEY_') : '';
        if ('' === $key) {
            throw new \RuntimeException('_COOKIE_KEY_ is not defined.');
        }

        return hash_hmac('sha256', 'mintymcpserver-oauth-session', $key);
    }

    public function nonce(): string
    {
        if (null === $this->state) {
            $this->state = self::emptyState();
        }

        return $this->state['nonce'];
    }

    public function csrfToken(): string
    {
        return hash_hmac('sha256', 'csrf|' . $this->nonce(), $this->secret);
    }

    public function isValidCsrfToken(string $token): bool
    {
        return null !== $this->state && '' !== $token && hash_equals($this->csrfToken(), $token);
    }

    /**
     * Employee logged in for this authorization request, or null.
     */
    public function employeeFor(string $fingerprint): ?int
    {
        if (null === $this->state || $this->state['id_employee'] <= 0 || $this->state['expires'] <= $this->now
            || !hash_equals($this->state['fingerprint'], $fingerprint)
        ) {
            return null;
        }

        return $this->state['id_employee'];
    }

    public function logIn(int $idEmployee, string $fingerprint): void
    {
        // A fresh nonce at login: a CSRF token seen before the login is no longer valid after it.
        $this->state = [
            'id_employee' => $idEmployee,
            'fingerprint' => $fingerprint,
            'expires' => $this->now + self::LOGIN_TTL_SECONDS,
        ] + self::emptyState();
    }

    /**
     * Right password, e-mail code not checked yet.
     *
     * @param string $challenge random id of the code sent (see EmailCodeVerifier)
     */
    public function startVerification(int $idEmployee, string $fingerprint, string $challenge): void
    {
        $this->state = [
            'fingerprint' => $fingerprint,
            'expires' => $this->now + self::LOGIN_TTL_SECONDS,
            'pending' => $idEmployee,
            'challenge' => $challenge,
        ] + self::emptyState();
    }

    /**
     * Employee waiting for their e-mail code on this authorization request, or null.
     *
     * @return array{id_employee: int, challenge: string}|null
     */
    public function pendingVerification(string $fingerprint): ?array
    {
        if (null === $this->state || $this->state['pending'] <= 0 || '' === $this->state['challenge']
            || $this->state['expires'] <= $this->now || !hash_equals($this->state['fingerprint'], $fingerprint)
        ) {
            return null;
        }

        return ['id_employee' => $this->state['pending'], 'challenge' => $this->state['challenge']];
    }

    public function logOut(): void
    {
        $this->state = self::emptyState();
    }

    public function cookieValue(): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode($this->state ?? [])), '+/', '-_'), '=');

        return $payload . '.' . hash_hmac('sha256', $payload, $this->secret);
    }

    /**
     * @return array{nonce: string, id_employee: int, fingerprint: string, expires: int, pending: int, challenge: string}
     */
    private static function emptyState(): array
    {
        return ['nonce' => bin2hex(random_bytes(16)), 'id_employee' => 0, 'fingerprint' => '', 'expires' => 0, 'pending' => 0, 'challenge' => ''];
    }

    /**
     * @return array{nonce: string, id_employee: int, fingerprint: string, expires: int, pending: int, challenge: string}|null
     */
    private function decode(?string $value): ?array
    {
        if (null === $value || '' === $value || strlen($value) > 1024 || 1 !== substr_count($value, '.')) {
            return null;
        }

        [$payload, $signature] = explode('.', $value);
        if (!hash_equals(hash_hmac('sha256', $payload, $this->secret), $signature)) {
            return null;
        }

        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        if (!is_array($data) || !isset($data['nonce'], $data['id_employee'], $data['fingerprint'], $data['expires'])
            || !is_string($data['nonce']) || !is_int($data['id_employee']) || !is_string($data['fingerprint']) || !is_int($data['expires'])
        ) {
            return null;
        }

        // Cookies written before the e-mail code existed have no pending stage.
        $pending = $data['pending'] ?? 0;
        $challenge = $data['challenge'] ?? '';

        return [
            'nonce' => $data['nonce'],
            'id_employee' => $data['id_employee'],
            'fingerprint' => $data['fingerprint'],
            'expires' => $data['expires'],
            'pending' => is_int($pending) ? $pending : 0,
            'challenge' => is_string($challenge) ? $challenge : '',
        ];
    }
}
