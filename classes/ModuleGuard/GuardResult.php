<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ModuleGuard;

/**
 * What the guard found for one module on one shop.
 *
 * The structure decides: a version outside the tested range only adds a warning while every
 * declared table and column is there, and a version inside it does not save a missing column.
 */
final class GuardResult
{
    /** Installed, enabled, structure present, version within the tested range. */
    public const OK = 'ok';
    /** Installed, enabled, structure present, version outside the tested range: allowed with a warning. */
    public const UNTESTED_VERSION = 'untested_version';
    public const NOT_INSTALLED = 'not_installed';
    /** Installed but not enabled on this shop. */
    public const INACTIVE = 'inactive';
    /** A declared table or column is missing. */
    public const STRUCTURE_MISSING = 'structure_missing';
    /** information_schema could not be read: the structure is unknown. */
    public const UNCHECKED = 'unchecked';

    /**
     * @param array<string, list<string>> $missing missing columns by table; an empty list means the whole table is missing
     */
    public function __construct(
        public readonly ModuleRequirement $requirement,
        public readonly string $status,
        public readonly ?string $installedVersion = null,
        public readonly array $missing = [],
    ) {
    }

    /**
     * Whether the tools may write into the module's data.
     */
    public function allowsWrite(): bool
    {
        return self::OK === $this->status || self::UNTESTED_VERSION === $this->status;
    }

    /**
     * Whether the tools may read: everything but a module that runs with a structure that is not
     * the expected one. A module missing or disabled is left to the tool (it says so itself).
     */
    public function allowsRead(): bool
    {
        return self::STRUCTURE_MISSING !== $this->status;
    }

    /**
     * Warning to add to the tool answer, null when there is none.
     */
    public function warning(): ?string
    {
        $requirement = $this->requirement;

        return match ($this->status) {
            self::UNTESTED_VERSION => sprintf(
                '%s %s is installed, and these tools were tested with %s %s: its tables have every column the tools use, '
                . 'but check the result on the shop.',
                $requirement->module,
                (string) $this->installedVersion,
                $requirement->module,
                $requirement->testedRange()
            ),
            self::UNCHECKED => sprintf('The tables of %s could not be checked before this call: see the module log.', $requirement->module),
            default => null,
        };
    }

    /**
     * Why a write (or a read, for a missing structure) is refused.
     */
    public function refusal(string $tool): string
    {
        $requirement = $this->requirement;
        $module = $requirement->module . (null === $this->installedVersion ? '' : ' ' . $this->installedVersion);

        return match ($this->status) {
            self::NOT_INSTALLED => sprintf('%s refused: the module %s is not installed on this shop. Nothing was written.', $tool, $requirement->module),
            self::INACTIVE => sprintf('%s refused: the module %s is installed but not enabled on this shop. Nothing was written.', $tool, $module),
            self::STRUCTURE_MISSING => sprintf(
                '%s refused: the module %s lacks what the tool uses (%s). Nothing was read or written.',
                $tool,
                $module,
                $this->describeMissing()
            ),
            self::UNCHECKED => sprintf('%s refused: the tables of the module %s could not be checked. Nothing was written.', $tool, $module),
            default => sprintf('%s: the module %s is ready.', $tool, $module),
        };
    }

    public function hint(): string
    {
        return match ($this->status) {
            self::NOT_INSTALLED, self::INACTIVE => sprintf('Install or enable %s on this shop in the back office (Modules > Module Manager) first.', $this->requirement->module),
            self::STRUCTURE_MISSING => sprintf(
                // No reset: it deletes the menu links of ps_mainmenu and every block of PrettyBlocks.
                'Upgrade %s in the back office (Modules > Module Manager) so that its tables are complete. '
                . 'Never reset or uninstall it to fix this: that deletes its content. '
                . 'Advanced Parameters > MCP server lists what is missing.',
                $this->requirement->module
            ),
            default => 'Try again; if it persists, see the module log (var/logs/mintymcpserver-*.log).',
        };
    }

    /**
     * "table ps_x missing; ps_y.column_a, ps_y.column_b missing"
     */
    public function describeMissing(): string
    {
        $parts = [];
        foreach ($this->missing as $table => $columns) {
            $parts[] = [] === $columns
                ? sprintf('table %s%s missing', _DB_PREFIX_, $table)
                : implode(', ', array_map(static fn (string $column): string => _DB_PREFIX_ . $table . '.' . $column, $columns)) . ' missing';
        }

        return implode('; ', $parts);
    }
}
