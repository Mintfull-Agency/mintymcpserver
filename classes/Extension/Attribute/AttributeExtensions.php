<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * Publishes the tools other modules declare with MCP attributes (#[McpTool], #[PsMcpTool]),
 * next to the ones added through the actionMintyMcpServerRegisterTools hook.
 *
 * Each such module gets two rights, declared for it and disabled until a super administrator
 * enables them: "<module>.tools.read" for its read-only tools and "<module>.tools.write" for the
 * others, both checked against the employee's permission on the Modules page. Those tools run
 * with the module's own access (ps_mcp_tools calls the webservice with a key that holds every
 * permission): nothing tells whether they return customers or orders, so they also require
 * personal_data.read, and a connection told that personal data is masked never gets them.
 * A tool can name another right in its meta ("minty/right"): a built-in one or one its module
 * declares in the actionMintyMcpServerRegisterRights hook. A module hooked on
 * actionMintyMcpServerRegisterTools is read through the hook only, so that its tools are not
 * published twice.
 *
 * @internal
 */
final class AttributeExtensions
{
    /** Meta key naming the right a tool requires instead of the module's default one. */
    public const META_RIGHT = 'minty/right';

    /** Back-office tab of the default rights: the Modules page, view to read, edit to change. */
    public const RIGHTS_TAB = 'AdminModulesSf';

    private static ?self $shared = null;

    /** Errors already logged, so that they are not written on every request. */
    private const LOG_FILE = 'mintymcpserver/attribute-errors.json';

    /** Kinds of default rights (read, write) each module needs. */
    private const RIGHTS_FILE = 'mintymcpserver/attribute-rights.json';

    /** @var array<string, list<AttributeTool>> tools read so far, by module */
    private array $tools = [];

    private readonly OnceLog $log;

    private readonly CacheFile $rightsCache;

    /**
     * $modules lists the modules publishing attribute tools, on the context shop only (true) or on any shop (false).
     *
     * @param \Closure(bool): list<array{module: string, version: string, label: string, dir: string, classes: list<array{class: string, file: string}>}> $modules
     */
    public function __construct(
        ModuleLogger $logger,
        private readonly \Closure $modules,
        private readonly AttributeReader $reader = new AttributeReader(),
        ?OnceLog $log = null,
        ?CacheFile $rightsCache = null,
    ) {
        $this->log = $log ?? new OnceLog($logger);
        $this->rightsCache = $rightsCache ?? new CacheFile(null);
    }

    /**
     * One instance per request: the rights and the tools are read at different moments.
     */
    public static function createDefault(): self
    {
        if (null === self::$shared) {
            $logger = new ModuleLogger();
            $scanner = new ModuleScanner($logger);
            self::$shared = new self(
                $logger,
                static fn (bool $contextShopOnly): array => $scanner->modules($contextShopOnly),
                log: new OnceLog($logger, CacheFile::inCacheDir(self::LOG_FILE)),
                rightsCache: CacheFile::inCacheDir(self::RIGHTS_FILE),
            );
        }

        return self::$shared;
    }

    /**
     * Identifier of a module's default right: "<module>.tools.read" or "<module>.tools.write".
     */
    public static function defaultRightId(string $module, bool $readOnly): string
    {
        return strtolower($module) . ($readOnly ? '.tools.read' : '.tools.write');
    }

    /**
     * Declares the default rights the attribute tools of each module need.
     *
     * @param list<string> $hookedModules modules hooked on actionMintyMcpServerRegisterTools, left to the hook
     */
    public function loadRights(RightCatalog $catalog, array $hookedModules): void
    {
        $cached = $this->rightsCache->read();
        $fresh = [];
        foreach ($this->listModules(false) as $module) {
            if (in_array($module['module'], $hookedModules, true)) {
                continue;
            }
            // Every request builds the rights, the anonymous OAuth endpoints included: the classes are
            // only read when the module, its version or its list of tool classes changes.
            $key = self::scope($module) . '#' . sha1(serialize($module['classes']));
            $kinds = $cached[$key] ?? null;
            if (!is_array($kinds) || [] !== array_diff($kinds, ['read', 'write'])) {
                $kinds = [];
                foreach ($this->toolsOf($module) as $tool) {
                    if (!isset($tool->meta[self::META_RIGHT])) {
                        $kinds[] = $tool->readOnly ? 'read' : 'write';
                    }
                }
                $kinds = array_values(array_unique($kinds));
            }
            $fresh[$key] = $kinds;
            foreach ($kinds as $kind) {
                $readOnly = 'read' === $kind;
                try {
                    $right = self::defaultRight($module['module'], $module['label'], $readOnly);
                    if (!$catalog->has($right)) {
                        $catalog->register($right, $module['module']);
                    }
                } catch (\Throwable $e) {
                    $this->log->error(self::scope($module), sprintf('The right %s of the module %s could not be declared, its MCP tools are skipped: %s', self::defaultRightId($module['module'], $readOnly), $module['module'], $e->getMessage()), [
                        'module' => $module['module'],
                    ]);
                }
            }
        }
        if ($fresh != $cached) {
            // Not written: the classes are read again on the next request, nothing else changes.
            $this->rightsCache->write($fresh);
        }
    }

    /**
     * Adds the attribute tools of the modules enabled on the context shop.
     *
     * @param list<string> $hookedModules modules hooked on actionMintyMcpServerRegisterTools, left to the hook
     */
    public function loadTools(ToolRegistry $registry, RightCatalog $catalog, array $hookedModules): void
    {
        foreach ($this->listModules(true) as $module) {
            if (in_array($module['module'], $hookedModules, true)) {
                continue;
            }
            foreach ($this->toolsOf($module) as $tool) {
                try {
                    // The default rights stand for tools that may return anything: personal data too.
                    $alsoRequires = isset($tool->meta[self::META_RIGHT]) ? [] : [Capability::PERSONAL_DATA_READ];
                    $registry->add(AttributeToolAdapter::definition($tool, self::rightFor($tool, $catalog), $alsoRequires));
                } catch (\Throwable $e) {
                    $this->log->error(self::scope($module), sprintf('The MCP tool %s::%s of the module %s is skipped: %s', $tool->class, $tool->method, $tool->module, $e->getMessage()), [
                        'module' => $tool->module,
                    ]);
                }
            }
        }
    }

    private static function rightFor(AttributeTool $tool, RightCatalog $catalog): RightInterface
    {
        $id = $tool->meta[self::META_RIGHT] ?? self::defaultRightId($tool->module, $tool->readOnly);
        if (!is_string($id)) {
            throw new \InvalidArgumentException(sprintf('the meta key "%s" takes the identifier of a right', self::META_RIGHT));
        }
        $right = $catalog->get($id);
        if (null === $right) {
            throw new \InvalidArgumentException(sprintf('it requires the right "%s", which is neither built in nor declared by the module', $id));
        }
        if ($right instanceof ExtensionRight && $right->module() !== strtolower($tool->module)) {
            throw new \InvalidArgumentException(sprintf('it requires the right "%s", which belongs to another module', $id));
        }

        return $right;
    }

    private static function defaultRight(string $module, string $label, bool $readOnly): ExtensionRight
    {
        // Plain text of limited length on the settings and consent pages: the module's name is free text.
        $name = trim((string) preg_replace('/[\s<>\x00-\x1F\x7F]+/u', ' ', strip_tags($label)));
        $name = '' === $name ? $module : mb_substr($name, 0, 80);

        return new ExtensionRight(
            self::defaultRightId($module, $readOnly),
            self::RIGHTS_TAB,
            $readOnly ? 'read' : 'update',
            $readOnly ? sprintf('Use the read-only MCP tools of %s', $name) : sprintf('Use the MCP tools of %s that change the shop', $name),
            $name,
            // Nothing tells whether those tools return customers, orders or addresses: assume they may.
            true
        );
    }

    /**
     * @param array{module: string, version: string} $module
     */
    private static function scope(array $module): string
    {
        return $module['module'] . '@' . $module['version'];
    }

    /**
     * @return list<array{module: string, version: string, label: string, dir: string, classes: list<array{class: string, file: string}>}>
     */
    private function listModules(bool $contextShopOnly): array
    {
        try {
            return ($this->modules)($contextShopOnly);
        } catch (\Throwable $e) {
            // No module version to tie it to: logged once an hour, so that a lasting failure is not forgotten.
            $this->log->error('scan@' . date('Y-m-d H'), sprintf('The modules with MCP tools declared with attributes could not be listed: %s', $e->getMessage()), [
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return [];
        }
    }

    /**
     * @param array{module: string, version: string, label: string, dir: string, classes: list<array{class: string, file: string}>} $module
     *
     * @return list<AttributeTool>
     */
    private function toolsOf(array $module): array
    {
        $name = $module['module'];
        if (isset($this->tools[$name])) {
            return $this->tools[$name];
        }

        $scope = self::scope($module);
        $onError = function (string $message) use ($name, $scope): void {
            $this->log->error($scope, $message, ['module' => $name]);
        };
        $tools = [];
        // Composer classes of the module (src/): PrestaShop only loads them when it builds the module.
        $autoload = $module['dir'] . 'vendor/autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
        foreach ($module['classes'] as $entry) {
            $class = $entry['class'];
            try {
                $file = $module['dir'] . $entry['file'];
                // is_file() first: require_once would print a warning, into the MCP response in debug mode.
                if (!class_exists($class) && !str_contains($entry['file'], '..') && is_file($file)) {
                    require_once $file;
                }
                if (!class_exists($class, false)) {
                    $onError(sprintf('The class %s of the module %s was not found in %s.', $class, $name, $entry['file']));
                    continue;
                }
                array_push($tools, ...$this->reader->read($class, $name, $onError));
            } catch (\Throwable $e) {
                $onError(sprintf('The MCP tools of %s (module %s) could not be read: %s', $class, $name, $e->getMessage()));
            }
        }

        return $this->tools[$name] = $tools;
    }
}
