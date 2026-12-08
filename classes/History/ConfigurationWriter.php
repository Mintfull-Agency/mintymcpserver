<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Finds which module wrote a configuration key as a side effect of a hook, from the call stack of
 * Configuration::updateValue().
 *
 * When a tool saves a product, the core runs the hooks of the other modules, and a module that
 * refreshes its access token from one of them (ps_accounts does, on PrestaShop 9) is the one that
 * calls Configuration::updateValue(): the innermost module of the stack, with a hook dispatch
 * (Hook::exec()) further out. A key a tool writes on purpose is not a side effect, even when the
 * tool belongs to another module through the extension API: the tool's code calls
 * Configuration::updateValue() with no hook dispatch further out, so null is returned and the
 * write is treated as the tool's own.
 */
final class ConfigurationWriter
{
    private const WRITE_METHODS = ['updatevalue', 'updateglobalvalue', 'set'];
    private const HOOK_CLASSES = ['hook', 'hookcore'];
    private const HOOK_METHODS = ['exec', 'corecallhook', 'callhookon', 'execwithoutcache'];

    /**
     * @param list<array{file?: string, class?: string, function?: string}> $frames as debug_backtrace() returns them, innermost first
     * @param string $modulesDir _PS_MODULE_DIR_
     * @param string $classDir   _PS_CLASS_DIR_, where the core's Hook.php is
     *
     * @return string|null the technical name of the module that wrote the key from one of its hooks,
     *                     or null: no module code wrote it (the core alone), no hook dispatch called
     *                     the writer (a tool's own write, whichever module the tool comes from), or
     *                     the stack holds no configuration write
     */
    public static function hookedModuleOf(array $frames, string $modulesDir, string $classDir): ?string
    {
        $modulesDir = self::directory($modulesDir);
        $hookFile = self::directory($classDir) . 'Hook.php';
        $start = null;
        foreach ($frames as $index => $frame) {
            if (self::isConfigurationWrite($frame)) {
                // The outermost one: Configuration::updateGlobalValue() calls updateValue(), the
                // Symfony adapter calls the legacy class.
                $start = $index;
            } elseif (null !== $start) {
                break;
            }
        }
        if (null === $start) {
            return null;
        }
        $count = count($frames);
        for ($index = $start; $index < $count; ++$index) {
            $file = str_replace('\\', '/', $frames[$index]['file'] ?? '');
            if (!str_starts_with($file, $modulesDir)) {
                continue;
            }
            $name = strstr(substr($file, strlen($modulesDir)), '/', true);
            if (false === $name || '' === $name) {
                continue;
            }

            // A side effect only when a hook dispatch, further out, called the writer's code.
            return self::hasHookDispatch(array_slice($frames, $index + 1), $hookFile) ? $name : null;
        }

        return null;
    }

    /**
     * @param list<array{file?: string, class?: string, function?: string}> $frames
     */
    private static function hasHookDispatch(array $frames, string $hookFile): bool
    {
        foreach ($frames as $frame) {
            $class = ltrim(strtolower($frame['class'] ?? ''), '\\');
            $function = strtolower($frame['function'] ?? '');
            if (in_array($class, self::HOOK_CLASSES, true) && in_array($function, self::HOOK_METHODS, true)) {
                return true;
            }
            // A call made from the core's Hook.php itself: the hook method of a module.
            if ($hookFile === str_replace('\\', '/', $frame['file'] ?? '')) {
                return true;
            }
        }

        return false;
    }

    private static function directory(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/') . '/';
    }

    /**
     * @param array{file?: string, class?: string, function?: string} $frame
     */
    private static function isConfigurationWrite(array $frame): bool
    {
        $class = ltrim(strtolower($frame['class'] ?? ''), '\\');
        $function = strtolower($frame['function'] ?? '');
        if (!in_array($function, self::WRITE_METHODS, true)) {
            return false;
        }

        return in_array($class, ['configuration', 'configurationcore'], true)
            || ('set' === $function && 'prestashop\\prestashop\\adapter\\configuration' === $class);
    }
}
