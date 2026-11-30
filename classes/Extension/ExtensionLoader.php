<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightRegistrar;

/**
 * Runs the extension hooks one module at a time.
 *
 * Calling each hooked module on its own tells which module is declaring a right (so it can
 * only use its own name), and a module that throws is logged and skipped without taking the
 * MCP server or the other modules down.
 *
 * @internal
 */
final class ExtensionLoader
{
    /**
     * @param \Closure(string): list<array{id_module: int, module: string}> $hookedModules modules hooked on a hook, in execution order
     * @param \Closure(string, array<string, mixed>, int): void $execute runs a hook for one module
     */
    public function __construct(
        private readonly ModuleLogger $logger,
        private readonly \Closure $hookedModules,
        private readonly \Closure $execute,
    ) {
    }

    public static function createDefault(): self
    {
        return new self(
            new ModuleLogger(),
            static function (string $hookName): array {
                // Outside PrestaShop (unit tests, tooling) no module can be hooked.
                if (!class_exists('Hook')) {
                    return [];
                }
                $registrations = \Hook::getHookModuleExecList($hookName);
                $modules = [];
                foreach (is_array($registrations) ? $registrations : [] as $registration) {
                    if (is_array($registration) && isset($registration['id_module'], $registration['module'])) {
                        $modules[] = ['id_module' => (int) $registration['id_module'], 'module' => (string) $registration['module']];
                    }
                }

                return $modules;
            },
            static function (string $hookName, array $params, int $idModule): void {
                \Hook::exec($hookName, $params, $idModule, true);
            }
        );
    }

    /**
     * Fills the catalog with the rights of the modules hooked on actionMintyMcpServerRegisterRights.
     */
    public function loadRights(RightCatalog $catalog): void
    {
        $this->runPerModule(
            McpServerFactory::HOOK_REGISTER_RIGHTS,
            static fn (string $module): array => [
                'rights' => new RightRegistrar($catalog, $module),
                'api_version' => McpServerFactory::EXTENSION_API_VERSION,
            ]
        );
    }

    /**
     * Lets the modules hooked on actionMintyMcpServerRegisterTools add their tools and prompts.
     */
    public function loadTools(ToolRegistry $registry): void
    {
        $this->runPerModule(
            McpServerFactory::HOOK_REGISTER_TOOLS,
            static fn (string $module): array => [
                'registry' => $registry,
                'api_version' => McpServerFactory::EXTENSION_API_VERSION,
            ]
        );
    }

    /**
     * @param \Closure(string): array<string, mixed> $paramsFor hook parameters for one module
     */
    private function runPerModule(string $hookName, \Closure $paramsFor): void
    {
        try {
            $modules = ($this->hookedModules)($hookName);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('The modules hooked on %s could not be listed: %s', $hookName, $e->getMessage()), [
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return;
        }

        foreach ($modules as $module) {
            try {
                ($this->execute)($hookName, $paramsFor($module['module']), $module['id_module']);
            } catch (\Throwable $e) {
                $this->logger->error(sprintf('The module %s failed in %s, its MCP extensions are skipped: %s', $module['module'], $hookName, $e->getMessage()), [
                    'module' => $module['module'],
                    'file' => $e->getFile() . ':' . $e->getLine(),
                ]);
            }
        }
    }
}
