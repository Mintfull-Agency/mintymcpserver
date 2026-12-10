<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Finds the modules that publish MCP tools with attributes: enabled, and whose isMcpCompliant()
 * returns true (the convention of ps_mcp_server), then the classes of the files of their src/
 * directory that use a tool attribute: ps_mcp_server only looks there too, so a tool is served by
 * both servers or by none.
 *
 * Instantiating every module and reading their files is too slow for each MCP call: the result
 * is cached per module and version in the PrestaShop cache directory, a module that could not be
 * read included (logged once). Upgrading a module, clearing the cache (Advanced Parameters >
 * Performance) or removing one of the cached files makes it read again.
 *
 * @internal
 */
final class ModuleScanner
{
    private const CACHE_FILE = 'mintymcpserver/attribute-tools.json';

    /** Bigger files are generated code or data, never tool classes. */
    private const MAX_FILE_SIZE = 512000;

    /** Directories that never hold the module's own tool classes. */
    private const SKIPPED_DIRECTORIES = ['vendor', 'node_modules', 'tests', 'test', 'translations', 'mails', 'views', 'upgrade', '.git'];

    private readonly CacheFile $cache;

    public function __construct(private readonly ModuleLogger $logger, ?CacheFile $cache = null)
    {
        $this->cache = $cache ?? CacheFile::inCacheDir(self::CACHE_FILE);
    }

    /**
     * Modules come in installation order (id_module): when two of them publish the same tool name,
     * the registry keeps the first one, and that must not change from one call to the next.
     *
     * @param bool $contextShopOnly true: only the modules enabled on the context shop; false: on any shop
     *
     * @return list<array{module: string, version: string, label: string, dir: string, classes: list<array{class: string, file: string}>}>
     */
    public function modules(bool $contextShopOnly): array
    {
        // Outside PrestaShop (unit tests, tooling) there is no module to read.
        if (!class_exists('Db') || !class_exists('Module') || !defined('_PS_MODULE_DIR_') || !defined('_DB_PREFIX_')) {
            return [];
        }

        $idShop = $contextShopOnly && class_exists('Shop') ? (int) \Shop::getContextShopID() : 0;
        $rows = \Db::getInstance()->executeS(
            'SELECT m.`name`, m.`version`, MAX(ms.`id_shop` = ' . $idShop . ') AS in_shop
            FROM `' . _DB_PREFIX_ . 'module` m
            INNER JOIN `' . _DB_PREFIX_ . 'module_shop` ms ON ms.`id_module` = m.`id_module`
            WHERE m.`active` = 1
            GROUP BY m.`id_module`, m.`name`, m.`version`
            ORDER BY m.`id_module`'
        );

        $cache = $this->cache->read();
        $fresh = [];
        $modules = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $name = (string) ($row['name'] ?? '');
            if ('mintymcpserver' === $name || 1 !== preg_match('/^[A-Za-z0-9_-]{1,64}\z/', $name)) {
                continue;
            }
            $version = (string) ($row['version'] ?? '');
            $key = $name . '@' . $version;
            $directory = _PS_MODULE_DIR_ . $name . '/';
            $entry = $cache[$key] ?? null;
            // Files deployed without a version change (git, rsync, FTP): a listed file gone means read again.
            if (null === $entry || !self::isValidEntry($entry) || !self::filesExist($directory, $entry['classes'])) {
                $entry = $this->inspect($name, $version);
            }
            $fresh[$key] = $entry;
            if ($entry['compliant'] && (0 === $idShop || '1' === (string) ($row['in_shop'] ?? '0'))) {
                $modules[] = ['module' => $name, 'version' => $version, 'label' => $entry['label'], 'dir' => $directory, 'classes' => $entry['classes']];
            }
        }

        if ($fresh != $cache && !$this->cache->write($fresh)) {
            // Not fatal: the modules are read again on the next call.
            $this->logger->warning(sprintf('The list of modules with MCP tools declared with attributes could not be cached in %s.', $this->cache->directory()));
        }

        return $modules;
    }

    /**
     * Whether a module's main file declares isMcpCompliant(): a cheap filter before building the
     * module. A method inherited from a parent class or a trait is not seen.
     */
    public static function declaresMcpCompliance(string $mainFile): bool
    {
        if (!is_file($mainFile) || !is_readable($mainFile)) {
            return false;
        }

        return 1 === preg_match('/\bfunction\s+isMcpCompliant\b/i', (string) file_get_contents($mainFile));
    }

    /**
     * Fully qualified names of the classes declared in a PHP source, anonymous classes aside.
     *
     * @return list<string>
     */
    public static function classesDeclaredIn(string $code): array
    {
        $tokens = \PhpToken::tokenize($code);
        $count = count($tokens);
        $namespace = '';
        $classes = [];
        for ($i = 0; $i < $count; ++$i) {
            if ($tokens[$i]->is(T_NAMESPACE)) {
                $namespace = '';
                for ($j = $i + 1; $j < $count && !$tokens[$j]->is([';', '{']); ++$j) {
                    if ($tokens[$j]->is([T_STRING, T_NAME_QUALIFIED])) {
                        $namespace .= $tokens[$j]->text;
                    }
                }
                $i = $j;
                continue;
            }
            if (!$tokens[$i]->is(T_CLASS)) {
                continue;
            }
            $previous = self::significant($tokens, $i, -1);
            if (null !== $previous && $previous->is([T_DOUBLE_COLON, T_NEW])) {
                continue;
            }
            $next = self::significant($tokens, $i, 1);
            if (null !== $next && $next->is(T_STRING)) {
                $classes[] = ('' === $namespace ? '' : $namespace . '\\') . $next->text;
            }
        }

        return $classes;
    }

    /**
     * A module that cannot be read is cached as not compliant, so that it is neither built nor logged
     * on every request.
     *
     * @return array{compliant: bool, label: string, classes: list<array{class: string, file: string}>}
     */
    private function inspect(string $name, string $version): array
    {
        // Building every enabled module runs their constructors and loads their vendor/ in this
        // request: only the ones whose main file declares isMcpCompliant() are built.
        if (!self::declaresMcpCompliance(_PS_MODULE_DIR_ . $name . '/' . $name . '.php')) {
            return ['compliant' => false, 'label' => $name, 'classes' => []];
        }
        try {
            $module = \Module::getInstanceByName($name);
            if (!$module instanceof \Module || !method_exists($module, 'isMcpCompliant') || true !== $module->isMcpCompliant()) {
                return ['compliant' => false, 'label' => $name, 'classes' => []];
            }

            return [
                'compliant' => true,
                'label' => is_string($module->displayName) && '' !== trim($module->displayName) ? $module->displayName : $name,
                'classes' => self::toolClassesIn(_PS_MODULE_DIR_ . $name),
            ];
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('The module %s %s could not be checked for MCP tools declared with attributes, it is skipped until it is upgraded or the cache is cleared: %s', $name, $version, $e->getMessage()), [
                'module' => $name,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return ['compliant' => false, 'label' => $name, 'classes' => []];
        }
    }

    /**
     * Classes that may declare tools, in the src/ directory of a module (ps_mcp_server's rule).
     *
     * @return list<array{class: string, file: string}> file relative to the module directory
     */
    public static function toolClassesIn(string $moduleDirectory): array
    {
        $directory = rtrim($moduleDirectory, '/');
        if (!is_dir($directory . '/src')) {
            return [];
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($directory . '/src', \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => $file->isDir()
                ? !in_array(strtolower($file->getFilename()), self::SKIPPED_DIRECTORIES, true)
                : 'php' === strtolower($file->getExtension()) && 'index.php' !== $file->getFilename()
        ));

        $classes = [];
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            $relative = substr($file->getPathname(), strlen($directory) + 1);
            if ($file->getSize() > self::MAX_FILE_SIZE) {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (!AttributeReader::mayDeclareTools($code)) {
                continue;
            }
            foreach (self::classesDeclaredIn($code) as $class) {
                $classes[] = ['class' => $class, 'file' => $relative];
            }
        }
        usort($classes, static fn (array $a, array $b): int => [$a['file'], $a['class']] <=> [$b['file'], $b['class']]);

        return $classes;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function significant(array $tokens, int $from, int $step): ?\PhpToken
    {
        for ($i = $from + $step; isset($tokens[$i]); $i += $step) {
            if (!$tokens[$i]->isIgnorable()) {
                return $tokens[$i];
            }
        }

        return null;
    }

    /**
     * @phpstan-assert-if-true array{compliant: bool, label: string, classes: list<array{class: string, file: string}>} $entry
     */
    private static function isValidEntry(mixed $entry): bool
    {
        if (!is_array($entry) || !is_bool($entry['compliant'] ?? null) || !is_string($entry['label'] ?? null) || !is_array($entry['classes'] ?? null)) {
            return false;
        }
        foreach ($entry['classes'] as $class) {
            if (!is_array($class) || !is_string($class['class'] ?? null) || !is_string($class['file'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array{class: string, file: string}> $classes
     */
    private static function filesExist(string $directory, array $classes): bool
    {
        foreach ($classes as $class) {
            if (!is_file($directory . $class['file'])) {
                return false;
            }
        }

        return true;
    }
}
