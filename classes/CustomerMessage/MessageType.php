<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

/**
 * What a message to a customer is for. Each type has its own mail templates and rules, so the
 * assistant fills in fields and never writes an e-mail freely.
 *
 * Order news (delay, missing product) already goes through order_update with message_to_customer
 * (the core order message and its e-mail), and customer service answers through
 * customer_thread_reply: no type here duplicates them.
 */
enum MessageType: string
{
    /** A thank-you or a goodwill gesture, with or without a cart rule reserved to the customer. */
    case GOODWILL = 'goodwill';

    /**
     * Mail template (file name without extension) in mails/<iso>/ of the module.
     */
    public function template(bool $withCartRule): string
    {
        return match ($this) {
            self::GOODWILL => $withCartRule ? 'mintymcpserver_goodwill_voucher' : 'mintymcpserver_goodwill',
        };
    }

    /**
     * Commercial messages need a way to stop them (unsubscribe link) and a delay between two of them.
     */
    public function isCommercial(): bool
    {
        return match ($this) {
            self::GOODWILL => true,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $type): string => $type->value, self::cases());
    }

    /**
     * Every template of every type, for the mail layouts.
     *
     * @return list<string>
     */
    public static function templates(): array
    {
        $templates = [];
        foreach (self::cases() as $type) {
            $templates[] = $type->template(false);
            $templates[] = $type->template(true);
        }

        return array_values(array_unique($templates));
    }
}
