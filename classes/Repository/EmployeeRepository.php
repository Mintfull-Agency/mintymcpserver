<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

class EmployeeRepository
{
    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * Employee matching an email with the database collation, the same comparison as Employee::getByEmail()
     * (case and accents folded): the login throttle must count every spelling of an account together.
     */
    public function idByEmail(string $email): ?int
    {
        if (!\Validate::isEmail($email)) {
            return null;
        }

        $id = (int) $this->db->getValue(
            'SELECT `id_employee` FROM `' . _DB_PREFIX_ . 'employee` WHERE `email` = \'' . pSQL($email) . '\''
            . ' ORDER BY `active` DESC, `id_employee` ASC' // Db::getValue() adds LIMIT 1
        );

        return $id > 0 ? $id : null;
    }
}
