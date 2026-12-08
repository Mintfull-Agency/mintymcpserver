<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerService;

/**
 * The four statuses of a customer service thread, as stored in customer_thread.status.
 * "open" is what the back office counts as unread, "closed" as handled.
 */
enum ThreadStatus: string
{
    case OPEN = 'open';
    case CLOSED = 'closed';
    case PENDING1 = 'pending1';
    case PENDING2 = 'pending2';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Open (new or re-opened, not handled yet)',
            self::CLOSED => 'Closed (handled)',
            self::PENDING1 => 'Pending 1 (will be answered later)',
            self::PENDING2 => 'Pending 2 (will be answered later)',
        };
    }
}
