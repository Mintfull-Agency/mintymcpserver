<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ModuleGuard;

/**
 * What a group of tools needs from a third-party module before it reads or writes its data:
 * the module, the versions the tools were tested with, and the tables and columns they use.
 */
final class ModuleRequirement
{
    /**
     * @param string $module technical name, as in the module table
     * @param string $label name shown to people
     * @param string $minTestedVersion oldest version the tools were tested with
     * @param string $maxTestedVersion newest version the tools were tested with
     * @param array<string, list<string>> $tables columns read or written, by table name without the shop prefix
     * @param string $tools the tools concerned, for messages ("menu_*")
     * @param list<string> $exemptTools tools of the group that never touch the declared tables: not guarded
     */
    public function __construct(
        public readonly string $module,
        public readonly string $label,
        public readonly string $minTestedVersion,
        public readonly string $maxTestedVersion,
        public readonly array $tables,
        public readonly string $tools,
        public readonly array $exemptTools = [],
    ) {
    }

    public function testedRange(): string
    {
        return $this->minTestedVersion === $this->maxTestedVersion
            ? $this->minTestedVersion
            : $this->minTestedVersion . ' to ' . $this->maxTestedVersion;
    }
}
