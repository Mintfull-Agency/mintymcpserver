<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

use Mintfull\MintyMcpServer\Exception\ConflictException;

/**
 * How many messages may go out: per call (fixed), per shop in 24 hours and per customer (a delay
 * between two of them), both set in Settings. Test e-mails to the employee count in none of them.
 */
final class SendLimits
{
    public const MAX_RECIPIENTS_PER_CALL = 20;

    public function __construct(
        public readonly int $dailyCap,
        public readonly int $cooldownDays,
    ) {
    }

    /**
     * @throws ConflictException when the shop would go over its 24-hour cap
     */
    public function assertDailyRoom(int $sentLast24Hours, int $toSend): void
    {
        if (0 === $this->dailyCap) {
            throw new ConflictException(
                'Thank-you and goodwill e-mails are switched off on this shop (limit of 0 per 24 hours).',
                'An administrator can raise the limit in Advanced Parameters > MCP server > Settings > Limits and network.'
            );
        }
        $left = $this->left($sentLast24Hours);
        if ($toSend > $left) {
            throw new ConflictException(
                sprintf(
                    '%d e-mails would go over the limit of the shop: %d per 24 hours, %d already sent, %d left.',
                    $toSend,
                    $this->dailyCap,
                    $sentLast24Hours,
                    $left
                ),
                $left > 0
                    ? sprintf('Send to %d customers at most now, the others later.', $left)
                    : 'Try again later, or use the shop\'s e-mailing tool for a campaign.'
            );
        }
    }

    public function left(int $sentLast24Hours): int
    {
        return max(0, $this->dailyCap - $sentLast24Hours);
    }

    /**
     * Date from which the customer may get another message, null when they may get one now.
     */
    public function nextAllowed(?string $lastSentAt, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (null === $lastSentAt || '' === $lastSentAt || 0 === $this->cooldownDays) {
            return null;
        }
        try {
            $next = (new \DateTimeImmutable($lastSentAt))->modify(sprintf('+%d days', $this->cooldownDays));
        } catch (\Exception) {
            return null;
        }

        return $next > $now ? $next : null;
    }
}
