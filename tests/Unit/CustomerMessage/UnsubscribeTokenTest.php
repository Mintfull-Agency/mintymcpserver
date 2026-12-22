<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerMessage;

use Mintfull\MintyMcpServer\CustomerMessage\UnsubscribeToken;
use PHPUnit\Framework\TestCase;

final class UnsubscribeTokenTest extends TestCase
{
    public function testCustomerId_WithItsOwnToken_ReturnsTheCustomer(): void
    {
        $tokens = new UnsubscribeToken('secret');

        self::assertSame(42, $tokens->customerId($tokens->create(42, 1), 1));
    }

    public function testCustomerId_WithAnotherCustomerId_ReturnsNull(): void
    {
        $tokens = new UnsubscribeToken('secret');
        [, $signature] = explode('-', $tokens->create(42, 1), 2);

        self::assertNull($tokens->customerId('43-' . $signature, 1));
    }

    public function testCustomerId_FromAnotherShopOrSecret_ReturnsNull(): void
    {
        $token = (new UnsubscribeToken('secret'))->create(42, 1);

        self::assertNull((new UnsubscribeToken('secret'))->customerId($token, 2));
        self::assertNull((new UnsubscribeToken('other'))->customerId($token, 1));
    }

    public function testCustomerId_WithGarbage_ReturnsNull(): void
    {
        $tokens = new UnsubscribeToken('secret');

        foreach (['', '42', '42-', 'abc-def', '-1-' . str_repeat('0', 32), "42-\0"] as $token) {
            self::assertNull($tokens->customerId($token, 1), $token);
        }
    }
}
