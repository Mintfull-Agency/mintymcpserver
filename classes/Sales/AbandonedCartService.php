<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Sales;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Service\StatsService;
use Mintfull\MintyMcpServer\Support\Money;
use Mintfull\MintyMcpServer\Support\PersonalDataMasker;

/**
 * Abandoned carts: carts with products, created more than N hours ago (24 h, the back office rule),
 * that never became an order. Guest checkouts and anonymous visitors included.
 */
class AbandonedCartService
{
    public const DEFAULT_AGE_HOURS = 24;
    public const MAX_AGE_HOURS = 8760;
    private const MAX_LINES_PER_CART = 20;

    public function __construct(
        private readonly CartRepository $carts,
        private readonly \Closure $now,
    ) {
    }

    public static function create(\Db $db): self
    {
        return new self(new CartRepository($db), static fn (): \DateTimeImmutable => new \DateTimeImmutable());
    }

    /**
     * @return array<string, mixed>
     */
    public function list(
        ?string $dateFrom,
        ?string $dateTo,
        int $olderThanHours,
        string $customerType,
        ?int $idCustomer,
        bool $revealPersonalData,
        int $idShop,
        int $idLang,
        int $limit,
        int $offset,
    ): array {
        if (!in_array($customerType, AbandonedCartFilter::CUSTOMER_TYPES, true)) {
            throw new InvalidArgumentsException(sprintf('customer_type must be one of: %s.', implode(', ', AbandonedCartFilter::CUSTOMER_TYPES)));
        }
        if ($olderThanHours < 1 || $olderThanHours > self::MAX_AGE_HOURS) {
            throw new InvalidArgumentsException(sprintf('older_than_hours must be between 1 and %d.', self::MAX_AGE_HOURS));
        }

        [$from, $to, $days] = StatsService::period($dateFrom, $dateTo);
        /** @var \DateTimeImmutable $now */
        $now = ($this->now)();
        $createdBefore = $now->modify(sprintf('-%d hours', $olderThanHours))->format('Y-m-d H:i:s');
        $filter = new AbandonedCartFilter($from, $to, $createdBefore, $customerType, $idCustomer);

        $found = $this->carts->abandoned($filter, $idShop, $limit, $offset);
        $lines = $this->carts->lines(
            array_map(static fn (array $row): int => (int) $row['id_cart'], $found['rows']),
            $idShop,
            $idLang
        );

        $carts = [];
        foreach ($found['rows'] as $row) {
            $idCart = (int) $row['id_cart'];
            $cartLines = $lines[$idCart] ?? [];
            $value = 0.0;
            $units = 0;
            foreach ($cartLines as $line) {
                $value += (int) $line['quantity'] * (float) $line['unit_price_tax_excl'];
                $units += (int) $line['quantity'];
            }

            $carts[] = [
                'cart_id' => $idCart,
                'date_add' => (string) $row['date_add'],
                'date_upd' => (string) $row['date_upd'],
                'customer' => self::customer($row, $revealPersonalData),
                'units' => $units,
                'estimated_value_tax_excl' => Money::round($value),
                'products' => array_map(static fn (array $line): array => [
                    'product_id' => (int) $line['id_product'],
                    'combination_id' => (int) $line['id_product_attribute'],
                    'name' => (string) $line['name'],
                    'reference' => (string) $line['reference'],
                    'quantity' => (int) $line['quantity'],
                    'unit_price_tax_excl' => Money::round($line['unit_price_tax_excl']),
                ], array_slice($cartLines, 0, self::MAX_LINES_PER_CART)),
                'products_truncated' => count($cartLines) > self::MAX_LINES_PER_CART,
            ];
        }

        return [
            'period' => ['from' => substr($from, 0, 10), 'to' => substr($to, 0, 10), 'days' => $days],
            'older_than_hours' => $olderThanHours,
            'customer_type' => $customerType,
            'currency' => (string) \Currency::getIsoCodeById((int) \Configuration::get('PS_CURRENCY_DEFAULT')),
            'definitions' => 'A cart is abandoned when it holds products, was created in the period more than older_than_hours ago and '
                . 'never became an order. Values are estimates at catalog base price, tax excluded, in the shop default currency: '
                . 'specific prices, discounts, taxes and shipping are not applied.',
            'personal_data_masked' => !$revealPersonalData,
            'carts' => $carts,
            'returned' => count($carts),
            'total_count' => $found['total'],
            'offset' => $offset,
            'total_estimated_value_tax_excl' => Money::round($this->carts->abandonedValue($filter, $idShop)),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    private static function customer(array $row, bool $reveal): ?array
    {
        $idCustomer = (int) $row['id_customer'];
        if (0 === $idCustomer) {
            return null;
        }

        $lastName = (string) $row['lastname'];
        $email = (string) $row['email'];

        return [
            'customer_id' => $idCustomer,
            'firstname' => (string) $row['firstname'],
            'lastname' => $reveal ? $lastName : PersonalDataMasker::lastName($lastName),
            'email' => $reveal ? $email : PersonalDataMasker::email($email),
            'is_guest' => (bool) $row['is_guest'],
        ];
    }
}
