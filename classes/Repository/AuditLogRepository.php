<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Repository;

use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Log\ModuleLogger;

class AuditLogRepository
{
    /** Characters of the arguments column kept: longer JSON is cut there. */
    public const MAX_ARGUMENTS_LENGTH = 4000;

    public const TABLE = 'mintymcpserver_log';

    /** Choices of the tool filter: more than the tools of the module, so that rights of other modules fit. */
    public const MAX_TOOL_NAMES = 500;

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock current Unix time, for the tests
     */
    public function __construct(
        private readonly \Db $db,
        private readonly ModuleLogger $logger,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @return int|null id of the new row, null when it could not be written
     */
    public function add(AuditEntry $entry): ?int
    {
        // Written through ObjectModel so that actionObjectMintyMcpServerLog* hooks run (SIEM, alerts...).
        $log = new \MintyMcpServerLog();
        $log->id_mintymcpserver_token = $entry->idToken;
        $log->id_employee = $entry->idEmployee;
        $log->id_shop = $entry->idShop;
        $log->tool = mb_substr($entry->tool, 0, 64);
        $log->status = $entry->status;
        $log->message = null === $entry->message ? null : mb_substr($entry->message, 0, 255);
        $log->arguments = null === $entry->arguments ? null : mb_substr($entry->arguments, 0, self::MAX_ARGUMENTS_LENGTH);
        $log->duration_ms = max(0, $entry->durationMs);
        $log->ip = null === $entry->ip ? null : substr($entry->ip, 0, 45);

        if (!$log->add(true, true)) {
            // Never block the call because of the audit log, but never lose the failure either.
            $this->logger->error('Could not write the audit log', ['tool' => $entry->tool, 'db_error' => $this->db->getMsgError()]);

            return null;
        }

        return (int) $log->id;
    }

    /**
     * Calls of a token. The items of a batch dry run are left out, failed ones included: the batch
     * itself leaves one counted row, and the items have their own cap (countRecentPreviewsForToken()).
     */
    public function countRecentForToken(int $idToken, int $seconds): int
    {
        return $this->countRecentRows($idToken, $seconds, 'NOT IN');
    }

    /**
     * Items of batch dry runs of a token, whatever their outcome.
     */
    public function countRecentPreviewsForToken(int $idToken, int $seconds): int
    {
        return $this->countRecentRows($idToken, $seconds, 'IN');
    }

    /**
     * @param 'IN'|'NOT IN' $previews
     */
    private function countRecentRows(int $idToken, int $seconds, string $previews): int
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' WHERE `id_mintymcpserver_token` = ' . (int) $idToken
            . ' AND `date_add` > \'' . $this->secondsAgo($seconds) . '\''
            . ' AND `status` ' . $previews . ' (\'' . implode('\', \'', AuditEntry::PREVIEW_STATUS_OF) . '\')'
        );
    }

    /**
     * Recent events of one kind, for brute force and abuse throttling (OAuth login, registration).
     */
    public function countRecent(string $tool, ?string $status, ?string $ip, ?string $arguments, int $seconds): int
    {
        $sql = 'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' WHERE `tool` = \'' . pSQL($tool) . '\''
            . ' AND `date_add` > \'' . $this->secondsAgo($seconds) . '\'';
        if (null !== $status) {
            $sql .= ' AND `status` = \'' . pSQL($status) . '\'';
        }
        if (null !== $ip) {
            $sql .= ' AND `ip` = \'' . pSQL($ip) . '\'';
        }
        if (null !== $arguments) {
            // Same escaping as the stored column (TYPE_HTML): tags kept.
            $sql .= ' AND `arguments` = \'' . pSQL($arguments, true) . '\'';
        }

        return (int) $this->db->getValue($sql);
    }

    /**
     * Recent events of one kind started by one employee (back-office actions throttled per employee).
     *
     * @param list<string> $statuses counted statuses, every status when empty
     */
    public function countRecentForEmployee(string $tool, int $idEmployee, int $seconds, array $statuses = []): int
    {
        $sql = 'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE . '`'
            . ' WHERE `tool` = \'' . pSQL($tool) . '\''
            . ' AND `id_employee` = ' . (int) $idEmployee
            . ' AND `date_add` > \'' . $this->secondsAgo($seconds) . '\'';
        if ([] !== $statuses) {
            $sql .= ' AND `status` IN (\'' . implode('\', \'', array_map(static fn (string $status): string => pSQL($status), $statuses)) . '\')';
        }

        return (int) $this->db->getValue($sql);
    }

    /**
     * One page of the log of a shop, newest first, optionally limited to one employee, status or tool.
     *
     * @param string|null $status also finds the dry run items with the same outcome (AuditEntry::statusesOfFilter())
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function search(int $idShop, ?int $idEmployee, ?string $status, int $page, int $perPage, ?string $tool = null): array
    {
        $where = $this->scope($idShop, $idEmployee);
        if (null !== $status && '' !== $status) {
            $statuses = array_map(static fn (string $value): string => pSQL($value), AuditEntry::statusesOfFilter($status));
            $where .= ' AND l.`status` IN (\'' . implode('\', \'', $statuses) . '\')';
        }
        if (null !== $tool && '' !== $tool) {
            $where .= ' AND l.`tool` = \'' . pSQL($tool) . '\'';
        }

        $total = (int) $this->db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE . '` l' . $where);
        $rows = $this->db->executeS(
            'SELECT l.*, t.`name` AS token_name, CONCAT(e.`firstname`, \' \', e.`lastname`) AS employee_name'
            . ' FROM `' . _DB_PREFIX_ . self::TABLE . '` l'
            . ' LEFT JOIN `' . _DB_PREFIX_ . TokenRepository::TABLE . '` t ON (t.`id_mintymcpserver_token` = l.`id_mintymcpserver_token`)'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'employee` e ON (e.`id_employee` = l.`id_employee`)'
            . $where
            . ' ORDER BY l.`id_mintymcpserver_log` DESC'
            . ' LIMIT ' . max(0, ($page - 1) * $perPage) . ', ' . (int) $perPage
        );

        return ['total' => $total, 'rows' => is_array($rows) ? array_values($rows) : []];
    }

    /**
     * Names of the tools present in the log of a shop (what the employee may see), for the tool filter.
     *
     * @return list<string>
     */
    public function toolNames(int $idShop, ?int $idEmployee): array
    {
        $rows = $this->db->executeS(
            'SELECT DISTINCT l.`tool` FROM `' . _DB_PREFIX_ . self::TABLE . '` l'
            . $this->scope($idShop, $idEmployee)
            . ' ORDER BY l.`tool` ASC'
            . ' LIMIT ' . self::MAX_TOOL_NAMES
        );

        $names = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = (string) ($row['tool'] ?? '');
            if ('' !== $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    private function scope(int $idShop, ?int $idEmployee): string
    {
        $where = ' WHERE l.`id_shop` = ' . (int) $idShop;
        if (null !== $idEmployee) {
            $where .= ' AND l.`id_employee` = ' . (int) $idEmployee;
        }

        return $where;
    }

    /**
     * Bulk retention purge: a single DELETE, as PrestaShop does for its own logs (PrestaShopLogger::eraseAllLogs).
     */
    public function purgeOlderThan(int $days): void
    {
        $this->db->delete(self::TABLE, '`date_add` < \'' . $this->secondsAgo(max(1, $days) * 86400) . '\'');
    }

    /**
     * Same clock as date_add, which ObjectModel writes with the time of PHP. NOW() is the one of MySQL: with
     * another time zone, the calls of the last minute would count for hours, or not at all.
     */
    private function secondsAgo(int $seconds): string
    {
        return date('Y-m-d H:i:s', ($this->clock)() - $seconds);
    }
}
