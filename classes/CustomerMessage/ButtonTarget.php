<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

/**
 * Where the button of a message leads. A closed list: the module builds the link to a page of the
 * shop, so an e-mail sent from the shop can never carry an address typed by the assistant.
 */
enum ButtonTarget: string
{
    case SHOP = 'shop';
    case ACCOUNT_VOUCHERS = 'account_vouchers';
    case PRODUCT = 'product';
    case CONTACT = 'contact';

    /**
     * English label of the button, translated in the customer's language (Modules.Mintymcpserver.Shop).
     */
    public function label(): string
    {
        return match ($this) {
            self::SHOP => 'Visit the shop',
            self::ACCOUNT_VOUCHERS => 'See my vouchers',
            self::PRODUCT => 'See the product',
            self::CONTACT => 'Contact us',
        };
    }

    /**
     * The vouchers page is in the customer account: a guest has none.
     */
    public function needsAccount(): bool
    {
        return self::ACCOUNT_VOUCHERS === $this;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $target): string => $target->value, self::cases());
    }
}
