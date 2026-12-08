<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * Finds which module wrote a configuration key, from the call stack of Configuration::updateValue().
 *
 * The innermost module in the stack is the writer: when a tool saves a product, the core runs the
 * hooks of the other modules, and a module that refreshes its access token from one of them
 * (ps_accounts does, on PrestaShop 9) is the one that calls Configuration::updateValue(). A key
 * the tool writes itself has this module as its innermost module.
 */
final class ConfigurationWriter
{
    private const WRITE_METHODS = ['updatevalue', 'updateglobalvalue', 'set'];

    /**
     * @param list<array{file?: string, class?: string, function?: string}> $frames as debug_backtrace() returns them, innermost first
     *
     * @return string|null the technical name of the module, or null when no module code wrote it
     *                     (the core alone) or when the stack holds no configuration write
     */
    public static function moduleOf(array $frames, string $modulesDir): ?string
    {
        $modulesDir = rtrim(str_replace('\\', '/', $modulesDir), '/') . '/';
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
        for ($index = $start; $index < count($frames); ++$index) {
            $file = str_replace('\\', '/', $frames[$index]['file'] ?? '');
            if (!str_starts_with($file, $modulesDir)) {
                continue;
            }
            $name = strstr(substr($file, strlen($modulesDir)), '/', true);
            if (false !== $name && '' !== $name) {
                return $name;
            }
        }

        return null;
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
