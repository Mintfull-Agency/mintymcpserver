<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

/**
 * Customers a message may go to, the e-mails already sent (daily cap, delay between two messages)
 * and the customers who unsubscribed. The sent e-mails keep no address nor text: the subject only.
 *
 * The reads behind the limits and the unsubscriptions fail closed: a database error throws
 * CustomerMessageStoreException instead of reading as "nothing sent" or "nobody unsubscribed".
 * They bypass the query cache, since they run again under the lock of the shop (lock()).
 */
class CustomerMessageRepository
{
    private const TABLE = 'mintymcpserver_customer_message';
    private const OPTOUT_TABLE = 'mintymcpserver_customer_message_optout';
    /** Seconds a sending waits for another one of the same shop to finish. */
    private const LOCK_WAIT_SECONDS = 10;

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * Customers of the shop (or of its group when the group shares customers), not deleted.
     *
     * @param list<int> $idCustomers
     *
     * @return array<int, array<string, mixed>> by customer id
     */
    public function customers(array $idCustomers, int $idShop): array
    {
        if ([] === $idCustomers) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT c.`id_customer`, c.`firstname`, c.`lastname`, c.`email`, c.`id_lang`, c.`newsletter`, c.`optin`,'
            . ' c.`active`, c.`is_guest`, l.`iso_code`'
            . ' FROM `' . _DB_PREFIX_ . 'customer` c'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'lang` l ON (l.`id_lang` = c.`id_lang`)'
            . ' WHERE c.`deleted` = 0 AND c.`id_customer` IN (' . implode(',', array_map('intval', $idCustomers)) . ')'
            . $this->customerShopRestriction($idShop)
        );
        $customers = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $customers[(int) $row['id_customer']] = $row;
        }

        return $customers;
    }

    /**
     * @param list<int> $idCustomers
     *
     * @return list<int> those who asked not to get these messages
     */
    public function optedOut(array $idCustomers, int $idShop): array
    {
        if ([] === $idCustomers) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT `id_customer` FROM `' . _DB_PREFIX_ . self::OPTOUT_TABLE . '`'
            . ' WHERE `id_shop` = ' . (int) $idShop . ' AND `id_customer` IN (' . implode(',', array_map('intval', $idCustomers)) . ')',
            true,
            false
        );
        if (!is_array($rows)) {
            throw new CustomerMessageStoreException('The unsubscriptions could not be read: ' . $this->db->getMsgError());
        }

        return array_map(static fn (array $row): int => (int) $row['id_customer'], $rows);
    }

    public function optOut(int $idCustomer, int $idShop): bool
    {
        return $this->db->insert(
            self::OPTOUT_TABLE,
            ['id_customer' => $idCustomer, 'id_shop' => $idShop, 'date_add' => date('Y-m-d H:i:s')],
            false,
            true,
            \Db::INSERT_IGNORE
        );
    }

    public function isOptedOut(int $idCustomer, int $idShop): bool
    {
        return [] !== $this->optedOut([$idCustomer], $idShop);
    }

    /**
     * E-mails really sent to customers of the shop since this date (tests excluded).
     */
    public function sentSince(int $idShop, string $since): int
    {
        $count = $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' WHERE `id_shop` = ' . (int) $idShop . ' AND `is_test` = 0 AND `sent` = 1'
            . ' AND `date_add` >= \'' . pSQL($since) . '\'',
            false
        );
        // COUNT(*) always gives a row: false is an error, never "none sent".
        if (false === $count || null === $count) {
            throw new CustomerMessageStoreException('The e-mails sent could not be counted: ' . $this->db->getMsgError());
        }

        return (int) $count;
    }

    /**
     * Last message of this type really sent to each customer, tests excluded.
     *
     * @param list<int> $idCustomers
     *
     * @return array<int, string> customer id => date
     */
    public function lastSent(array $idCustomers, int $idShop, string $type): array
    {
        if ([] === $idCustomers) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT `id_customer`, MAX(`date_add`) AS `last_sent` FROM `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' WHERE `id_shop` = ' . (int) $idShop . ' AND `type` = \'' . pSQL($type) . '\' AND `is_test` = 0 AND `sent` = 1'
            . ' AND `id_customer` IN (' . implode(',', array_map('intval', $idCustomers)) . ')'
            . ' GROUP BY `id_customer`',
            true,
            false
        );
        if (!is_array($rows)) {
            throw new CustomerMessageStoreException('The last e-mails sent could not be read: ' . $this->db->getMsgError());
        }
        $last = [];
        foreach ($rows as $row) {
            $last[(int) $row['id_customer']] = (string) $row['last_sent'];
        }

        return $last;
    }

    public function record(
        int $idShop,
        int $idCustomer,
        int $idEmployee,
        ?int $idToken,
        string $type,
        int $idCartRule,
        string $subject,
        bool $isTest,
        bool $sent,
    ): bool {
        return $this->db->insert(self::TABLE, [
            'id_shop' => $idShop,
            'id_customer' => $idCustomer,
            'id_employee' => $idEmployee,
            'id_mintymcpserver_token' => null !== $idToken && $idToken > 0 ? $idToken : null,
            'type' => pSQL($type),
            'id_cart_rule' => $idCartRule,
            'subject' => pSQL(mb_substr($subject, 0, 255)),
            'is_test' => $isTest ? 1 : 0,
            'sent' => $sent ? 1 : 0,
            'date_add' => date('Y-m-d H:i:s'),
        ], true);
    }

    /**
     * Lets one sending of the shop at a time check the limits and send (MySQL named lock, held by
     * the connection until unlock() or its end). false when another one still runs after
     * LOCK_WAIT_SECONDS, or on a database error.
     */
    public function lock(int $idShop): bool
    {
        return 1 === (int) $this->db->getValue('SELECT GET_LOCK(\'' . pSQL(self::lockName($idShop)) . '\', ' . self::LOCK_WAIT_SECONDS . ')', false);
    }

    public function unlock(int $idShop): void
    {
        $this->db->getValue('SELECT RELEASE_LOCK(\'' . pSQL(self::lockName($idShop)) . '\')', false);
    }

    /**
     * Messages of the shop, most recent first.
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function search(int $idShop, ?int $idCustomer, bool $withTests, int $limit, int $offset): array
    {
        $where = ' WHERE m.`id_shop` = ' . (int) $idShop
            . (null !== $idCustomer ? ' AND m.`id_customer` = ' . (int) $idCustomer : '')
            . ($withTests ? '' : ' AND m.`is_test` = 0');
        $total = (int) $this->db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE . '` m' . $where);
        $rows = $this->db->executeS(
            'SELECT m.*, e.`firstname` AS `employee_firstname`, e.`lastname` AS `employee_lastname`'
            . ' FROM `' . _DB_PREFIX_ . self::TABLE . '` m'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON (e.`id_employee` = m.`id_employee`)'
            . $where
            . ' ORDER BY m.`date_add` DESC, m.`id_customer_message` DESC'
            . ' LIMIT ' . max(0, $offset) . ', ' . max(1, $limit)
        );

        return ['total' => $total, 'rows' => is_array($rows) ? array_values($rows) : []];
    }

    /**
     * A product the button may lead to: active and visible in this shop.
     */
    public function isProductVisible(int $idProduct, int $idShop): bool
    {
        return (bool) $this->db->getValue(
            'SELECT 1 FROM `' . _DB_PREFIX_ . 'product_shop` ps'
            . ' WHERE ps.`id_product` = ' . (int) $idProduct . ' AND ps.`id_shop` = ' . (int) $idShop
            . ' AND ps.`active` = 1 AND ps.`visibility` IN (\'both\', \'catalog\', \'search\')'
        );
    }

    /**
     * GDPR erasure or deletion of a customer: their messages and their refusal go with them.
     */
    public function eraseCustomer(int $idCustomer): bool
    {
        $result = $this->db->delete(self::TABLE, '`id_customer` = ' . (int) $idCustomer);

        return $this->db->delete(self::OPTOUT_TABLE, '`id_customer` = ' . (int) $idCustomer) && $result;
    }

    /**
     * Named locks are shared by the whole MySQL server: the name carries the database and the table
     * prefix, so two shops on the same server never wait for each other. 64 characters at most.
     */
    private static function lockName(int $idShop): string
    {
        return 'mcpmsg_' . substr(sha1(_DB_NAME_ . '|' . _DB_PREFIX_), 0, 20) . '_' . $idShop;
    }

    private function customerShopRestriction(int $idShop): string
    {
        $shop = new \Shop($idShop);
        $group = $shop->getGroup();
        if ($group->share_customer) {
            return ' AND c.`id_shop_group` = ' . (int) $group->id;
        }

        return ' AND c.`id_shop` = ' . (int) $idShop;
    }
}
