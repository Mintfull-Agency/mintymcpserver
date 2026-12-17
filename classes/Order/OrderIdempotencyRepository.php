<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

/**
 * The idempotency keys of order_create: which order a key created, so that a call retried after a
 * lost answer returns that order instead of creating a duplicate.
 *
 * A key belongs to one employee on one shop: another employee reusing it starts a new order and
 * never reads somebody else's. A row is reserved before the order is validated (id_order 0),
 * gets the cart once it exists and the order once it is created. Rows are kept 30 days.
 *
 * Each reservation gets a random token, and the writes that follow it match that token: a call
 * slower than the stale delay of OrderWriteService may find its reservation freed and taken by a
 * retry with the same key; its late writes then touch no row instead of the retry's one.
 */
class OrderIdempotencyRepository
{
    public const TABLE = 'mintymcpserver_order_idempotency';

    private const KEEP_DAYS = 30;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock current Unix time, for the tests
     */
    public function __construct(private readonly \Db $db, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @return array{request_hash: string, token: string, id_cart: int, id_order: int, age_seconds: int}|null
     */
    public function find(int $idShop, int $idEmployee, string $keyHash): ?array
    {
        $row = $this->db->getRow(
            'SELECT `request_hash`, `token`, `id_cart`, `id_order`, `date_add`'
            . ' FROM `' . _DB_PREFIX_ . self::TABLE . '`' . $this->where($idShop, $idEmployee, $keyHash)
            . ' AND `date_add` >= \'' . $this->keptSince() . '\'',
            false
        );
        if (!is_array($row) || [] === $row) {
            return null;
        }

        return [
            'request_hash' => (string) $row['request_hash'],
            'token' => (string) $row['token'],
            'id_cart' => (int) $row['id_cart'],
            'id_order' => (int) $row['id_order'],
            'age_seconds' => $this->ageOf((string) $row['date_add']),
        ];
    }

    /**
     * Reserves the key for a new order.
     *
     * @return string|null the token of the reservation, null when another call holds the key.
     *                     Impure: a second call can succeed once replay() freed a stale reservation.
     *
     * @phpstan-impure
     */
    public function reserve(int $idShop, int $idEmployee, string $keyHash, string $requestHash): ?string
    {
        $token = bin2hex(random_bytes(16));

        // Keys older than the retention give way: they are purged before the insertion.
        $this->db->execute('DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `date_add` < \'' . $this->keptSince() . '\'');

        $inserted = $this->db->insert(self::TABLE, [
            'id_shop' => $idShop,
            'id_employee' => $idEmployee,
            'key_hash' => pSQL($keyHash),
            'request_hash' => pSQL($requestHash),
            'token' => $token,
            'id_cart' => 0,
            'id_order' => 0,
            'date_add' => date('Y-m-d H:i:s', ($this->clock)()),
        ], false, true, \Db::INSERT_IGNORE);

        return $inserted && 1 === (int) $this->db->Affected_Rows() ? $token : null;
    }

    public function attachCart(int $idShop, int $idEmployee, string $keyHash, string $token, int $idCart): void
    {
        $this->db->update(self::TABLE, ['id_cart' => $idCart], $this->reservation($idShop, $idEmployee, $keyHash, $token));
    }

    public function complete(int $idShop, int $idEmployee, string $keyHash, string $token, int $idOrder): void
    {
        $this->db->update(self::TABLE, ['id_order' => $idOrder], $this->reservation($idShop, $idEmployee, $keyHash, $token));
    }

    /**
     * Frees a key whose order was not created, so that the same call can be made again.
     */
    public function release(int $idShop, int $idEmployee, string $keyHash, string $token): void
    {
        $this->db->delete(self::TABLE, $this->reservation($idShop, $idEmployee, $keyHash, $token) . ' AND `id_order` = 0');
    }

    /**
     * date_add is written with the time of PHP, so its age is measured with it too. With NOW(), a database
     * in another time zone makes a running reservation look stale, and a retry creates a second order.
     *
     * Both times are read back from their local form: when the clocks change, a reservation never looks
     * older than it is.
     */
    private function ageOf(string $dateAdd): int
    {
        return (int) strtotime(date('Y-m-d H:i:s', ($this->clock)())) - (int) strtotime($dateAdd);
    }

    private function keptSince(): string
    {
        return date('Y-m-d H:i:s', ($this->clock)() - self::KEEP_DAYS * 86400);
    }

    private function reservation(int $idShop, int $idEmployee, string $keyHash, string $token): string
    {
        return $this->condition($idShop, $idEmployee, $keyHash) . ' AND `token` = \'' . pSQL($token) . '\'';
    }

    private function where(int $idShop, int $idEmployee, string $keyHash): string
    {
        return ' WHERE ' . $this->condition($idShop, $idEmployee, $keyHash);
    }

    private function condition(int $idShop, int $idEmployee, string $keyHash): string
    {
        return '`id_shop` = ' . $idShop . ' AND `id_employee` = ' . $idEmployee . ' AND `key_hash` = \'' . pSQL($keyHash) . '\'';
    }
}
