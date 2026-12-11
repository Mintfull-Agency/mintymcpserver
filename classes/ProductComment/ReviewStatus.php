<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ProductComment;

/**
 * What the moderation lists of the productcomments configuration page show: reviews waiting for
 * approval (product_comment.validate = 0), approved ones (validate = 1), and reviews customers
 * reported as abusive (at least one row in product_comment_report, whatever their approval).
 */
enum ReviewStatus: string
{
    case PENDING = 'pending';
    case VALIDATED = 'validated';
    case REPORTED = 'reported';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $status): string => $status->value, self::cases());
    }
}
