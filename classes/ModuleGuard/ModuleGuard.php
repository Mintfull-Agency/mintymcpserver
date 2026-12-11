<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ModuleGuard;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;

/**
 * Checks a third-party module before the tools read or write its data: installed and enabled on
 * the shop, every declared table and column present, version within the tested range.
 *
 * The installed version comes from the module table (no network), the structure from
 * information_schema with the shop's table prefix. Both are read once per request and module.
 */
class ModuleGuard
{
    /** @var array<string, GuardResult> by module name and shop */
    private array $results = [];

    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly TableColumnsRepository $columns,
        private readonly ModuleLogger $logger,
    ) {
    }

    public function check(ModuleRequirement $requirement, int $idShop): GuardResult
    {
        return $this->results[$requirement->module . '@' . $idShop] ??= $this->inspect($requirement, $idShop);
    }

    /**
     * To call before a write: refuses unless the module runs with its whole structure.
     *
     * @return list<string> warnings to add to the tool answer
     *
     * @throws ConflictException when the write must not happen
     */
    public function beforeWrite(ModuleRequirement $requirement, int $idShop, string $tool): array
    {
        $result = $this->check($requirement, $idShop);
        if (!$result->allowsWrite()) {
            $this->refuse($result, $idShop, $tool);
        }

        return self::warnings($result);
    }

    /**
     * To call before a read: refuses only when the module runs without its expected structure.
     *
     * @return list<string> warnings to add to the tool answer
     *
     * @throws ConflictException when the read must not happen
     */
    public function beforeRead(ModuleRequirement $requirement, int $idShop, string $tool): array
    {
        $result = $this->check($requirement, $idShop);
        if (!$result->allowsRead()) {
            $this->refuse($result, $idShop, $tool);
        }

        return self::warnings($result);
    }

    private function inspect(ModuleRequirement $requirement, int $idShop): GuardResult
    {
        try {
            $module = $this->modules->find($requirement->module, $idShop);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('The module %s could not be read: %s', $requirement->module, $e->getMessage()), ['id_shop' => $idShop]);

            return new GuardResult($requirement, GuardResult::UNCHECKED);
        }
        if (null === $module) {
            return new GuardResult($requirement, GuardResult::NOT_INSTALLED);
        }
        $version = $module['version'];
        if (!$module['active']) {
            return new GuardResult($requirement, GuardResult::INACTIVE, $version);
        }

        try {
            $existing = $this->columns->columns(array_keys($requirement->tables));
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('The tables of %s could not be checked: %s', $requirement->module, $e->getMessage()), ['id_shop' => $idShop]);

            return new GuardResult($requirement, GuardResult::UNCHECKED, $version);
        }
        $missing = [];
        foreach ($requirement->tables as $table => $required) {
            if (!isset($existing[$table])) {
                $missing[$table] = [];

                continue;
            }
            $absent = array_values(array_diff(array_map('strtolower', $required), $existing[$table]));
            if ([] !== $absent) {
                $missing[$table] = $absent;
            }
        }
        if ([] !== $missing) {
            return new GuardResult($requirement, GuardResult::STRUCTURE_MISSING, $version, $missing);
        }

        $tested = version_compare($version, $requirement->minTestedVersion, '>=')
            && version_compare($version, $requirement->maxTestedVersion, '<=');

        return new GuardResult($requirement, $tested ? GuardResult::OK : GuardResult::UNTESTED_VERSION, $version);
    }

    /**
     * @throws ConflictException
     */
    private function refuse(GuardResult $result, int $idShop, string $tool): never
    {
        $message = $result->refusal($tool);
        $this->logger->warning($message, ['id_shop' => $idShop, 'module' => $result->requirement->module, 'status' => $result->status]);

        throw new ConflictException($message, $result->hint());
    }

    /**
     * @return list<string>
     */
    private static function warnings(GuardResult $result): array
    {
        $warning = $result->warning();

        return null === $warning ? [] : [$warning];
    }
}
