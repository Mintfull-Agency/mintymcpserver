<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Security\TokenAuthenticator;
use Mintfull\MintyMcpServer\Service\TokenIssuer;
use PHPUnit\Framework\TestCase;

final class TokenIssuerTest extends TestCase
{
    public function testGenerateSecret_Twice_ReturnsDistinctWellFormedSecrets(): void
    {
        $first = TokenIssuer::generateSecret();
        $second = TokenIssuer::generateSecret();

        self::assertNotSame($first, $second);
        self::assertTrue(TokenIssuer::looksLikeSecret($first));
        self::assertSame(64, strlen(TokenIssuer::hash($first)));
    }

    public function testExtractBearer_VariousHeaders_ReturnsToken(): void
    {
        self::assertSame('mcp_abc', TokenAuthenticator::extractBearer('Bearer mcp_abc'));
        self::assertSame('mcp_abc', TokenAuthenticator::extractBearer('bearer   mcp_abc '));
        self::assertNull(TokenAuthenticator::extractBearer('Basic dXNlcjpwYXNz'));
        self::assertNull(TokenAuthenticator::extractBearer(null));
    }
}
