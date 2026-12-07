<?php

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    define('_PS_VERSION_', '9.2.0');
}

/**
 * Test double of the module class: the upgrade scripts only register its history hooks.
 *
 * Declared without a class_exists() guard on purpose: the upgrade scripts are typed against
 * MintyMcpServer, so the double keeps that name, and a test that also loads the real module class
 * fails at once with "Cannot declare class" whatever the run order, instead of silently running
 * these tests against the real class.
 */
class MintyMcpServer
{
    public const ADMIN_TAB = 'AdminMintyMcpServer';
    public const HISTORY_HOOKS = ['actionObjectDeleteAfter', 'actionDeleteGDPRCustomer'];

    /** @var list<string|list<string>> */
    public array $registered = [];

    /**
     * @param string|list<string> $hookName
     */
    public function registerHook(string|array $hookName): bool
    {
        $this->registered[] = $hookName;

        return true;
    }
}

if (!class_exists('UpgradeTestDb')) {
    /**
     * Answers SHOW COLUMNS with the columns the history table has, and nothing else.
     */
    class UpgradeTestDb extends Db
    {
        /**
         * @param list<string> $columns
         * @param bool $altersFail ALTER TABLE returns false, as on an SQL error
         */
        public function __construct(private readonly array $columns, private readonly bool $altersFail = false)
        {
        }

        public function execute(string $sql, bool $useCache = true): bool
        {
            $this->queries[] = $sql;

            return !($this->altersFail && str_starts_with($sql, 'ALTER TABLE'));
        }

        public function executeS(string $sql, bool $array = true, bool $useCache = true): array
        {
            $this->queries[] = $sql;
            if (1 === preg_match("/^SHOW COLUMNS .* LIKE '([a-z_]+)'$/", $sql, $match)) {
                return in_array($match[1], $this->columns, true) ? [['Field' => $match[1]]] : [];
            }

            return [];
        }

        /**
         * @return list<string>
         */
        public function alters(): array
        {
            return array_values(array_filter($this->queries, static fn (string $sql): bool => str_starts_with($sql, 'ALTER TABLE')));
        }
    }
}
