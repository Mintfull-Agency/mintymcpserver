<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension;

use Mintfull\MintyMcpServer\Export\OrderDocuments;
use Mintfull\MintyMcpServer\Extension\Attribute\AttributeExtensions;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightRegistrar;

/**
 * Runs the extension hooks one module at a time, then publishes the tools other modules
 * declare with MCP attributes (#[McpTool], #[PsMcpTool]) when they do not use the hook.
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
     * @param AttributeExtensions|null $attributes tools declared with attributes, null to ignore them
     */
    public function __construct(
        private readonly ModuleLogger $logger,
        private readonly \Closure $hookedModules,
        private readonly \Closure $execute,
        private readonly ?AttributeExtensions $attributes = null,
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
            },
            AttributeExtensions::createDefault()
        );
    }

    /**
     * Fills the catalog with the rights of the modules hooked on actionMintyMcpServerRegisterRights,
     * then with the default rights of the tools declared with attributes.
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
        $this->attributes?->loadRights($catalog, $this->moduleNames(McpServerFactory::HOOK_REGISTER_TOOLS));
    }

    /**
     * Lets the modules hooked on actionMintyMcpServerRegisterTools add their tools and prompts,
     * then adds the tools the other modules declare with attributes.
     *
     * @param RightCatalog|null $rights catalog the registry checks the rights against (the request catalog by default)
     */
    public function loadTools(ToolRegistry $registry, ?RightCatalog $rights = null): void
    {
        $this->runPerModule(
            McpServerFactory::HOOK_REGISTER_TOOLS,
            static fn (string $module): array => [
                'registry' => $registry,
                'api_version' => McpServerFactory::EXTENSION_API_VERSION,
            ]
        );
        $this->attributes?->loadTools($registry, $rights ?? RightCatalog::shared(), $this->moduleNames(McpServerFactory::HOOK_REGISTER_TOOLS));
    }

    /**
     * @return list<string> technical names of the modules hooked on a hook, empty when they cannot be listed
     */
    private function moduleNames(string $hookName): array
    {
        try {
            return array_map(static fn (array $module): string => $module['module'], ($this->hookedModules)($hookName));
        } catch (\Throwable) {
            // Already logged by runPerModule().
            return [];
        }
    }

    /**
     * Lets the modules hooked on actionMintyMcpServerOrderDocuments add their files for one order of an export.
     * A module that throws is logged and noted as missing for this order; the others still run.
     */
    public function collectOrderDocuments(object $order, OrderDocuments $documents, int $idShop): void
    {
        $this->runPerModule(
            McpServerFactory::HOOK_ORDER_DOCUMENTS,
            static fn (string $module): array => [
                'order' => $order,
                'documents' => $documents->from($module),
                'id_shop' => $idShop,
                'api_version' => McpServerFactory::EXTENSION_API_VERSION,
            ],
            static function (string $module, \Throwable $e) use ($documents): void {
                // The message may hold paths or SQL: it stays in the module log.
                $documents->from($module)->addMissing('Documents of ' . $module, 'The module failed (details in the module log).');
            }
        );
        $documents->from('mintymcpserver');
    }

    /**
     * @param \Closure(string): array<string, mixed> $paramsFor hook parameters for one module
     * @param (\Closure(string, \Throwable): void)|null $onFailure called after a module failure is logged
     */
    private function runPerModule(string $hookName, \Closure $paramsFor, ?\Closure $onFailure = null): void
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
                if (null !== $onFailure) {
                    $onFailure($module['module'], $e);
                }
            }
        }
    }
}
