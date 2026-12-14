<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

/**
 * The token of the unsubscribe link of a commercial message: "<id_customer>-<signature>", signed
 * with a secret of the shop so nobody can unsubscribe someone else by changing the number. It does
 * not expire: an old e-mail must still let the customer say no.
 */
final class UnsubscribeToken
{
    private const SIGNATURE_LENGTH = 32;

    public function __construct(private readonly string $secret)
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('The unsubscribe token needs a secret.');
        }
    }

    public static function forShop(): self
    {
        return new self(_COOKIE_KEY_);
    }

    public function create(int $idCustomer, int $idShop): string
    {
        return $idCustomer . '-' . $this->signature($idCustomer, $idShop);
    }

    /**
     * The customer id of a valid token for this shop, null otherwise.
     */
    public function customerId(string $token, int $idShop): ?int
    {
        if (1 !== preg_match('/^([1-9]\d{0,9})-([a-f0-9]{' . self::SIGNATURE_LENGTH . '})$/', $token, $matches)) {
            return null;
        }
        $idCustomer = (int) $matches[1];

        return hash_equals($this->signature($idCustomer, $idShop), $matches[2]) ? $idCustomer : null;
    }

    private function signature(int $idCustomer, int $idShop): string
    {
        return substr(hash_hmac('sha256', 'mintymcpserver|customer_message_optout|' . $idCustomer . '|' . $idShop, $this->secret), 0, self::SIGNATURE_LENGTH);
    }
}
