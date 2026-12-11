<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Idempotency keys of order_create (table mintymcpserver_order_key): a client that lost the answer
 * of a call retries it with the same key and gets the order created the first time, instead of a
 * second order and a second confirmation e-mail.
 *
 * A key belongs to one employee on one shop and lives 24 hours. The row is written before the
 * order (primary key: two parallel calls cannot both create an order), completed with the order id
 * as soon as PrestaShop returns it, and removed when nothing was created so that the key can be
 * used again. Only hashes are stored: the key and the arguments of the call are never kept.
 */
class OrderCreationKeys
{
    public const TABLE = 'mintymcpserver_order_key';
    public const LIFETIME = 86400;
    public const MAX_LENGTH = 64;

    public function __construct(
        private readonly \Db $db,
        private readonly ?ModuleLogger $logger = null,
    ) {
    }

    /**
     * Reserves the key for this call. Null: the key is new, the order can be created. Otherwise the
     * id of the order already created with it.
     *
     * @throws ConflictException the key was used for other arguments, or its call has not finished
     */
    public function claim(int $idShop, int $idEmployee, string $key, string $requestHash, int $now): ?int
    {
        $this->db->execute(
            'DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `date_add` < \'' . pSQL(date('Y-m-d H:i:s', $now - self::LIFETIME)) . '\''
        );
        $inserted = $this->db->insert(self::TABLE, [
            'id_shop' => $idShop,
            'id_employee' => $idEmployee,
            'key_hash' => pSQL(self::hash($key)),
            'request_hash' => pSQL($requestHash),
            'date_add' => pSQL(date('Y-m-d H:i:s', $now)),
        ], false, true, \Db::INSERT_IGNORE);
        if ($inserted && 1 === (int) $this->db->Affected_Rows()) {
            return null;
        }

        $row = $this->db->getRow(
            'SELECT `request_hash`, `id_order` FROM `' . _DB_PREFIX_ . self::TABLE . '`' . $this->where($idShop, $idEmployee, $key)
        );
        if (!is_array($row) || [] === $row) {
            throw new \RuntimeException('The idempotency key could not be stored: ' . $this->db->getMsgError());
        }

        return self::replay((string) $row['request_hash'], null === $row['id_order'] ? null : (int) $row['id_order'], $requestHash);
    }

    public function complete(int $idShop, int $idEmployee, string $key, int $idOrder): void
    {
        if (!$this->db->execute(
            'UPDATE `' . _DB_PREFIX_ . self::TABLE . '` SET `id_order` = ' . (int) $idOrder . $this->where($idShop, $idEmployee, $key)
        )) {
            // The order exists, but a retry with this key is refused as "in progress" until the row expires.
            $this->logFailure('The order was created but its idempotency key could not be completed', $idShop, $idEmployee, $idOrder);
        }
    }

    /**
     * Nothing was created: the key can be used again.
     */
    public function release(int $idShop, int $idEmployee, string $key): void
    {
        if (!$this->db->execute(
            'DELETE FROM `' . _DB_PREFIX_ . self::TABLE . '`' . $this->where($idShop, $idEmployee, $key) . ' AND `id_order` IS NULL'
        )) {
            // Nothing was created, but the key stays refused as "in progress" until the row expires.
            $this->logFailure('No order was created and the idempotency key could not be released', $idShop, $idEmployee, null);
        }
    }

    private function logFailure(string $message, int $idShop, int $idEmployee, ?int $idOrder): void
    {
        $this->logger?->error($message, [
            'id_shop' => $idShop,
            'id_employee' => $idEmployee,
            'id_order' => $idOrder,
            'error' => $this->db->getMsgError(),
        ], $idEmployee);
    }

    /**
     * What a known key gives back: the order of the first call, when it was made with the same
     * arguments and has finished.
     *
     * @internal public for the unit tests
     */
    public static function replay(string $storedRequestHash, ?int $idOrder, string $requestHash): int
    {
        if (!hash_equals($storedRequestHash, $requestHash)) {
            throw new ConflictException(
                'This idempotency_key was already used for an order with other arguments: nothing was created.',
                'Use a new idempotency_key for each new order, and the same one only to retry the very same call.',
                ['idempotency_key' => 'used for other arguments']
            );
        }
        if (null === $idOrder || $idOrder <= 0) {
            throw new ConflictException(
                'A call with this idempotency_key has not finished, or stopped before PrestaShop returned the order: nothing was created by this call.',
                'Wait a moment and retry with the same key. If it keeps failing, look for the order with orders_search (id_customer) before creating it with a new key.',
                ['idempotency_key' => 'call in progress']
            );
        }

        return $idOrder;
    }

    /**
     * Checks a key given by the client: 1 to 64 letters, digits and - _ . : characters (a UUID fits).
     *
     * @internal public for the unit tests
     */
    public static function assertKey(string $key): void
    {
        if (1 !== preg_match('/^[A-Za-z0-9_.:-]{1,' . self::MAX_LENGTH . '}$/', $key)) {
            throw new InvalidArgumentsException(
                sprintf('idempotency_key must be 1 to %d letters, digits and - _ . : characters.', self::MAX_LENGTH),
                'Generate a UUID once for this order and reuse it only to retry the same call.',
                ['idempotency_key' => 'invalid']
            );
        }
    }

    /**
     * Fingerprint of the arguments of a call: a key reused for another order is refused.
     *
     * @param array<string, mixed> $arguments
     */
    public static function requestHash(array $arguments): string
    {
        return hash('sha256', json_encode($arguments, JSON_THROW_ON_ERROR));
    }

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    private function where(int $idShop, int $idEmployee, string $key): string
    {
        return ' WHERE `id_shop` = ' . (int) $idShop . ' AND `id_employee` = ' . (int) $idEmployee
            . ' AND `key_hash` = \'' . pSQL(self::hash($key)) . '\'';
    }
}
