<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

/**
 * What the back office does when an employee changes the status of a merchandise return, on
 * the page the shop really uses (Customer Service > Merchandise Returns):
 *
 * - the legacy page (AdminReturnController: PrestaShop 8.x, and 9.x with the
 *   "merchandise_return" feature flag off, the default before 9.2) saves the return and always
 *   e-mails the customer the "order_return_state" template; from 9.2 it also marks the lines
 *   cancelled when the new status cancels the return;
 * - the Symfony page (9.x with the flag on, the default from 9.2) saves the return and, from
 *   9.2 only, e-mails the customer when the status actually changes (9.0 and 9.1 send nothing).
 *
 * The decisions are taken here from facts read on the core (feature flag, presence of the core
 * methods) so they can be tested without PrestaShop.
 */
final class ReturnStatusBehaviour
{
    public const PAGE_LEGACY = 'legacy';
    public const PAGE_SYMFONY = 'symfony';

    private function __construct(
        public readonly string $page,
        private readonly bool $symfonySendsEmail,
        private readonly bool $legacyCancelsLines,
    ) {
    }

    /**
     * @param ?bool $flagInDatabase state of the merchandise_return feature flag, null when the core has no such flag (8.x)
     * @param ?bool $flagInEnvironment PS_FF_MERCHANDISE_RETURN when set, which takes precedence over the database
     * @param bool $symfonySendsEmail the Symfony command handler e-mails the customer (9.2 and later)
     * @param bool $legacyCancelsLines the legacy page marks the lines cancelled (9.2 and later)
     */
    public static function detect(?bool $flagInDatabase, ?bool $flagInEnvironment, bool $symfonySendsEmail, bool $legacyCancelsLines): self
    {
        // Without the flag, the Symfony routes of this page are not wired: the legacy page is used.
        $symfony = null !== $flagInDatabase && ($flagInEnvironment ?? $flagInDatabase);

        return new self($symfony ? self::PAGE_SYMFONY : self::PAGE_LEGACY, $symfonySendsEmail, $legacyCancelsLines);
    }

    public function sendsEmail(bool $statusChanges): bool
    {
        return self::PAGE_LEGACY === $this->page || ($statusChanges && $this->symfonySendsEmail);
    }

    public function cancelsLines(bool $newStatusCancels): bool
    {
        return self::PAGE_LEGACY === $this->page && $this->legacyCancelsLines && $newStatusCancels;
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'page' => $this->page,
            'emails_customer_on_status_change' => $this->sendsEmail(true),
            'note' => match (true) {
                self::PAGE_LEGACY === $this->page => 'The shop uses the legacy Merchandise Returns page: each status change e-mails the customer '
                    . '(template order_return_state)' . ($this->legacyCancelsLines ? ', and a status that cancels the return marks its products cancelled.' : '.'),
                $this->symfonySendsEmail => 'The shop uses the new Merchandise Returns page: a status change e-mails the customer (template order_return_state).',
                default => 'The shop uses the new Merchandise Returns page of PrestaShop 9.0 or 9.1, which changes the status without e-mailing '
                    . 'the customer: tell them another way if needed.',
            },
        ];
    }
}
