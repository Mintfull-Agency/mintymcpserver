<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerService;

/**
 * Customer service threads (Customers > Customer Service) and their messages, always within one
 * shop: a thread belongs to the shop it was opened on (customer_thread.id_shop).
 */
class CustomerThreadRepository
{
    /** Length of the last message excerpt read for the list: enough for the excerpt, bounded in memory. */
    private const EXCERPT_READ_LENGTH = 400;

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * Threads of the shop, last activity first.
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function search(ThreadFilter $filter, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $from = ' FROM `' . _DB_PREFIX_ . 'customer_thread` ct';
        $where = self::conditions($filter, $idShop, true);

        $total = (int) $this->db->getValue('SELECT COUNT(*)' . $from . $where);
        $rows = $this->db->executeS(
            'SELECT ct.`id_customer_thread`, ct.`id_contact`, ct.`id_customer`, ct.`id_order`, ct.`id_product`, ct.`id_lang`,'
            . ' ct.`status`, ct.`email`, ct.`date_add`, ct.`date_upd`,'
            . ' c.`firstname`, c.`lastname`, cl.`name` AS contact_name, l.`iso_code`, o.`reference` AS order_reference,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer_message` m WHERE m.`id_customer_thread` = ct.`id_customer_thread`) AS message_count,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer_message` m WHERE m.`id_customer_thread` = ct.`id_customer_thread`'
            . ' AND m.`id_employee` = 0 AND m.`read` = 0) AS unread_count,'
            . ' (SELECT m.`id_customer_message` FROM `' . _DB_PREFIX_ . 'customer_message` m WHERE m.`id_customer_thread` = ct.`id_customer_thread`'
            . ' ORDER BY m.`date_add` DESC, m.`id_customer_message` DESC LIMIT 1) AS id_last_message'
            . $from
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = ct.`id_customer`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'contact_lang` cl ON (cl.`id_contact` = ct.`id_contact` AND cl.`id_lang` = ' . $idLang . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'lang` l ON (l.`id_lang` = ct.`id_lang`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'orders` o ON (o.`id_order` = ct.`id_order`)'
            . $where
            . ' ORDER BY ct.`date_upd` DESC, ct.`id_customer_thread` DESC'
            . ' LIMIT ' . $offset . ', ' . $limit
        );

        return ['total' => $total, 'rows' => is_array($rows) ? array_values($rows) : []];
    }

    /**
     * Number of threads per status for the same filters, the status filter left out.
     *
     * @return array<string, int>
     */
    public function countByStatus(ThreadFilter $filter, int $idShop): array
    {
        $rows = $this->db->executeS(
            'SELECT ct.`status`, COUNT(*) AS total FROM `' . _DB_PREFIX_ . 'customer_thread` ct'
            . self::conditions($filter, $idShop, false)
            . ' GROUP BY ct.`status`'
        );
        $counts = array_fill_keys(ThreadStatus::values(), 0);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * The last message of each thread, its text cut to EXCERPT_READ_LENGTH characters.
     *
     * @param list<int> $messageIds
     *
     * @return array<int, array<string, mixed>> by id_customer_thread
     */
    public function lastMessages(array $messageIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $messageIds), static fn (int $id): bool => $id > 0));
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->executeS(
            'SELECT m.`id_customer_message`, m.`id_customer_thread`, m.`id_employee`, m.`private`, m.`date_add`,'
            . ' SUBSTRING(m.`message`, 1, ' . self::EXCERPT_READ_LENGTH . ') AS message, e.`firstname` AS employee_firstname, e.`lastname` AS employee_lastname'
            . ' FROM `' . _DB_PREFIX_ . 'customer_message` m'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON (e.`id_employee` = m.`id_employee`)'
            . ' WHERE m.`id_customer_message` IN (' . implode(', ', $ids) . ')'
        );
        $result = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $result[(int) $row['id_customer_thread']] = $row;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null null when the thread does not exist in this shop
     */
    public function find(int $idThread, int $idShop, int $idLang): ?array
    {
        $row = $this->db->getRow(
            'SELECT ct.`id_customer_thread`, ct.`id_shop`, ct.`id_contact`, ct.`id_customer`, ct.`id_order`, ct.`id_product`, ct.`id_lang`,'
            . ' ct.`status`, ct.`email`, ct.`token`, ct.`date_add`, ct.`date_upd`,'
            . ' c.`firstname`, c.`lastname`, c.`is_guest`, c.`deleted` AS customer_deleted,'
            . ' cl.`name` AS contact_name, co.`email` AS contact_email, l.`iso_code`, pl.`name` AS product_name'
            . ' FROM `' . _DB_PREFIX_ . 'customer_thread` ct'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = ct.`id_customer`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'contact` co ON (co.`id_contact` = ct.`id_contact`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'contact_lang` cl ON (cl.`id_contact` = ct.`id_contact` AND cl.`id_lang` = ' . $idLang . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'lang` l ON (l.`id_lang` = ct.`id_lang`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = ct.`id_product` AND pl.`id_lang` = ' . $idLang
            . ' AND pl.`id_shop` = ' . $idShop . ')'
            . ' WHERE ct.`id_customer_thread` = ' . $idThread . ' AND ct.`id_shop` = ' . $idShop,
            false
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Messages of a thread in the order they were written: the last $limit ones.
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function messages(int $idThread, int $limit): array
    {
        $total = (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer_message` m WHERE m.`id_customer_thread` = ' . $idThread
        );
        $rows = $this->db->executeS(
            // No m.`id_product`: the column only exists from PrestaShop 9 (the thread has its own id_product).
            'SELECT m.`id_customer_message`, m.`id_employee`, m.`message`, m.`file_name`, m.`private`, m.`read`, m.`date_add`,'
            . ' e.`firstname` AS employee_firstname, e.`lastname` AS employee_lastname'
            . ' FROM `' . _DB_PREFIX_ . 'customer_message` m'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON (e.`id_employee` = m.`id_employee`)'
            . ' WHERE m.`id_customer_thread` = ' . $idThread
            . ' ORDER BY m.`date_add` DESC, m.`id_customer_message` DESC'
            . ' LIMIT ' . $limit
        );

        return ['total' => $total, 'rows' => array_reverse(is_array($rows) ? array_values($rows) : [])];
    }

    /**
     * Summary of the order a thread is about, when it belongs to the same shop.
     *
     * @return array<string, mixed>|null
     */
    public function order(int $idOrder, int $idShop, int $idLang): ?array
    {
        $row = $this->db->getRow(
            'SELECT o.`id_order`, o.`reference`, o.`date_add`, o.`total_paid_tax_incl`, o.`valid`, o.`current_state`,'
            . ' cu.`iso_code` AS currency, osl.`name` AS state'
            . ' FROM `' . _DB_PREFIX_ . 'orders` o'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'currency` cu ON (cu.`id_currency` = o.`id_currency`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl ON (osl.`id_order_state` = o.`current_state` AND osl.`id_lang` = ' . $idLang . ')'
            . ' WHERE o.`id_order` = ' . $idOrder . ' AND o.`id_shop` = ' . $idShop,
            false
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Number of valid orders of a customer on this shop.
     */
    public function validOrderCount(int $idCustomer, int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` o WHERE o.`valid` = 1 AND o.`id_customer` = ' . $idCustomer . ' AND o.`id_shop` = ' . $idShop
        );
    }

    /**
     * Customer service contacts (Shop Parameters > Contact) offered on this shop, with their open threads.
     *
     * @return list<array<string, mixed>>
     */
    public function contacts(int $idShop, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT co.`id_contact`, co.`email`, co.`customer_service`, cl.`name`, cl.`description`,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer_thread` ct WHERE ct.`id_contact` = co.`id_contact`'
            . ' AND ct.`id_shop` = ' . $idShop . ' AND ct.`status` = \'' . ThreadStatus::OPEN->value . '\') AS open_threads,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer_thread` ct WHERE ct.`id_contact` = co.`id_contact`'
            . ' AND ct.`id_shop` = ' . $idShop . ') AS threads'
            . ' FROM `' . _DB_PREFIX_ . 'contact` co'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'contact_shop` cs ON (cs.`id_contact` = co.`id_contact` AND cs.`id_shop` = ' . $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'contact_lang` cl ON (cl.`id_contact` = co.`id_contact` AND cl.`id_lang` = ' . $idLang . ')'
            . ' ORDER BY co.`position` ASC, co.`id_contact` ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Threads opened without a contact (id_contact 0: messages sent from an order page) count too.
     */
    public function threadsWithoutContact(int $idShop): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'customer_thread` ct WHERE ct.`id_contact` = 0 AND ct.`id_shop` = ' . $idShop
        );
    }

    /**
     * Same statement as the back office ("Mark as handled", "Re-open"...): the status alone, the
     * date of the last message (date_upd) left as it is.
     *
     * @return int number of threads changed: 0 when the thread already had this status (not an error)
     *
     * @throws \RuntimeException when the statement fails
     */
    public function updateStatus(int $idThread, int $idShop, ThreadStatus $status): int
    {
        if (!$this->db->update(
            'customer_thread',
            ['status' => $status->value],
            '`id_customer_thread` = ' . $idThread . ' AND `id_shop` = ' . $idShop,
            1
        )) {
            throw new \RuntimeException($this->db->getMsgError());
        }

        return (int) $this->db->Affected_Rows();
    }

    /**
     * Read flag of the customer's messages (employee messages are not "unread" for the shop).
     *
     * No id_shop here (customer_message has none): callers check first that the thread belongs to the
     * shop of the connection (CustomerThreadService::load()), as for every other write on a thread.
     *
     * @return int number of messages changed
     */
    public function markCustomerMessages(int $idThread, bool $read): int
    {
        $this->db->update(
            'customer_message',
            ['read' => $read ? 1 : 0],
            '`id_customer_thread` = ' . $idThread . ' AND `id_employee` = 0 AND `read` = ' . ($read ? 0 : 1)
        );

        return (int) $this->db->Affected_Rows();
    }

    /**
     * WHERE clause of the thread list. Values are cast or escaped here, never taken as they come.
     */
    public static function conditions(ThreadFilter $filter, int $idShop, bool $withStatus): string
    {
        $where = ' WHERE ct.`id_shop` = ' . $idShop;
        if ($withStatus && [] !== $filter->statuses) {
            $where .= ' AND ct.`status` IN (' . implode(', ', array_map(
                static fn (ThreadStatus $status): string => '\'' . $status->value . '\'',
                $filter->statuses
            )) . ')';
        }
        if (null !== $filter->unread) {
            $where .= ' AND ' . ($filter->unread ? '' : 'NOT ') . 'EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'customer_message` mu'
                . ' WHERE mu.`id_customer_thread` = ct.`id_customer_thread` AND mu.`id_employee` = 0 AND mu.`read` = 0)';
        }
        if (null !== $filter->awaitingReply) {
            // The last public message: from the customer (id_employee 0) when a reply is awaited.
            $where .= ' AND (SELECT ma.`id_employee` FROM `' . _DB_PREFIX_ . 'customer_message` ma'
                . ' WHERE ma.`id_customer_thread` = ct.`id_customer_thread` AND ma.`private` = 0'
                . ' ORDER BY ma.`date_add` DESC, ma.`id_customer_message` DESC LIMIT 1) ' . ($filter->awaitingReply ? '= 0' : '> 0');
        }
        if (null !== $filter->idContact) {
            $where .= ' AND ct.`id_contact` = ' . $filter->idContact;
        }
        if (null !== $filter->idLang) {
            $where .= ' AND ct.`id_lang` = ' . $filter->idLang;
        }
        if (null !== $filter->from) {
            $where .= ' AND ct.`date_upd` >= \'' . pSQL($filter->from) . '\'';
        }
        if (null !== $filter->to) {
            $where .= ' AND ct.`date_upd` <= \'' . pSQL($filter->to) . '\'';
        }
        if (null !== $filter->idCustomer) {
            $where .= ' AND ct.`id_customer` = ' . $filter->idCustomer;
        }
        if (null !== $filter->idOrder) {
            $where .= ' AND ct.`id_order` = ' . $filter->idOrder;
        }
        if (null !== $filter->email) {
            $where .= ' AND ct.`email` = \'' . pSQL($filter->email) . '\'';
        }

        return $where;
    }
}
