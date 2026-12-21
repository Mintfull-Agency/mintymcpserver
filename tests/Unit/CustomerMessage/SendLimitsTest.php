<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerMessage;

use Mintfull\MintyMcpServer\CustomerMessage\SendLimits;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use PHPUnit\Framework\TestCase;

final class SendLimitsTest extends TestCase
{
    public function testAssertDailyRoom_WithinCap_DoesNotThrow(): void
    {
        (new SendLimits(50, 7))->assertDailyRoom(40, 10);

        $this->addToAssertionCount(1);
    }

    public function testAssertDailyRoom_OverCap_Throws(): void
    {
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('11 e-mails would go over the limit of the shop: 50 per 24 hours, 40 already sent, 10 left.');

        (new SendLimits(50, 7))->assertDailyRoom(40, 11);
    }

    public function testAssertDailyRoom_CapZero_IsSwitchedOff(): void
    {
        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('switched off');

        (new SendLimits(0, 7))->assertDailyRoom(0, 1);
    }

    public function testLeft_AboveCap_ReturnsZero(): void
    {
        self::assertSame(0, (new SendLimits(5, 7))->left(8));
    }

    public function testNextAllowed_WithinDelay_ReturnsTheDate(): void
    {
        $next = (new SendLimits(50, 7))->nextAllowed('2026-12-10 10:00:00', new \DateTimeImmutable('2026-12-14 09:00:00'));

        self::assertSame('2026-12-17 10:00', $next?->format('Y-m-d H:i'));
    }

    public function testNextAllowed_AfterDelayOrWithoutDelay_ReturnsNull(): void
    {
        $now = new \DateTimeImmutable('2026-12-14 09:00:00');

        self::assertNull((new SendLimits(50, 7))->nextAllowed('2026-12-01 10:00:00', $now));
        self::assertNull((new SendLimits(50, 0))->nextAllowed('2026-12-14 08:00:00', $now));
        self::assertNull((new SendLimits(50, 7))->nextAllowed(null, $now));
    }
}
