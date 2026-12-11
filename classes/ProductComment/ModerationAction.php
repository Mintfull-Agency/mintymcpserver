<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ProductComment;

/**
 * The moderation buttons of the productcomments configuration page.
 */
enum ModerationAction: string
{
    /** "Approve": the review is published on the product page. */
    case VALIDATE = 'validate';
    /** "Delete": the review, its criteria grades, reports and usefulness votes are deleted. */
    case REJECT = 'reject';
    /** "Not abusive": the reports of the review are deleted, the review stays as it is. */
    case CLEAR_REPORTS = 'clear_reports';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $action): string => $action->value, self::cases());
    }
}
