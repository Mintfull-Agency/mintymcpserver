<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\OAuth\Pkce;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PkceTest extends TestCase
{
    public function testChallengeFor_Rfc7636Example_MatchesAppendixB(): void
    {
        // RFC 7636 appendix B.
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Pkce::challengeFor('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));
    }

    public function testVerify_MatchingVerifier_ReturnsTrue(): void
    {
        self::assertTrue(Pkce::verify('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejectedProvider(): iterable
    {
        yield 'other verifier' => ['dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXX', 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'];
        yield 'verifier too short' => ['short', Pkce::challengeFor('short')];
        yield 'verifier with forbidden characters' => [str_repeat('a', 42) . '+', Pkce::challengeFor(str_repeat('a', 42) . '+')];
        yield 'plain method (challenge = verifier)' => [str_repeat('a', 43), str_repeat('a', 43)];
    }

    #[DataProvider('rejectedProvider')]
    public function testVerify_InvalidPair_ReturnsFalse(string $verifier, string $challenge): void
    {
        self::assertFalse(Pkce::verify($verifier, $challenge));
    }

    public function testIsValidChallenge_S256Shape_OnlyAccepts43Base64UrlCharacters(): void
    {
        self::assertTrue(Pkce::isValidChallenge('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'));
        self::assertFalse(Pkce::isValidChallenge('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM='));
        self::assertFalse(Pkce::isValidChallenge('too-short'));
    }
}
