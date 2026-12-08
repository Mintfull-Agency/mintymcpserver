<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerService;

/**
 * Filters of the thread list. Every one is optional; they add up.
 */
final class ThreadFilter
{
    /**
     * @param list<ThreadStatus> $statuses empty: any status
     * @param bool|null $unread true: threads holding a customer message not marked read; false: none
     * @param bool|null $awaitingReply true: the last public message comes from the customer; false: from an employee
     * @param string|null $from last activity on or after (Y-m-d H:i:s)
     * @param string|null $to last activity on or before (Y-m-d H:i:s)
     * @param string|null $email exact e-mail address of the thread (personal data)
     */
    public function __construct(
        public readonly array $statuses = [],
        public readonly ?bool $unread = null,
        public readonly ?bool $awaitingReply = null,
        public readonly ?int $idContact = null,
        public readonly ?int $idLang = null,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?int $idCustomer = null,
        public readonly ?int $idOrder = null,
        public readonly ?string $email = null,
    ) {
    }
}
