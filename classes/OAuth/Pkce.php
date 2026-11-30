<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\OAuth;

/**
 * Proof Key for Code Exchange (RFC 7636), S256 only as required by OAuth 2.1 and the MCP specification.
 */
final class Pkce
{
    public const METHOD = 'S256';

    public static function isValidVerifier(string $verifier): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier);
    }

    /**
     * An S256 challenge is the unpadded base64url encoding of a SHA-256 digest: 43 characters.
     */
    public static function isValidChallenge(string $challenge): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge);
    }

    public static function challengeFor(#[\SensitiveParameter] string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function verify(#[\SensitiveParameter] string $verifier, string $challenge): bool
    {
        return self::isValidVerifier($verifier) && hash_equals($challenge, self::challengeFor($verifier));
    }
}
