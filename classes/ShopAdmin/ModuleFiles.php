<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ShopAdmin;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PrestaShop\PrestaShop\Core\Module\Parser\ModuleParser;

/**
 * What the files of a module say about it: display name, version on disk, author and Module
 * Manager tab. Read by parsing the main class, as the core does for the version (ModuleParser,
 * PrestaShop 9.0.1+), so no module code runs and nothing is fetched from the network; the module
 * is loaded only when the parser is missing or fails.
 */
class ModuleFiles
{
    /**
     * Core ModuleParser, built on first use. Kept untyped on purpose: the class only exists from
     * PrestaShop 9.0.1 (checked with class_exists before use), and static analysis targets 9.0.0.
     */
    private mixed $parser = null;

    public function __construct(private readonly ModuleLogger $logger)
    {
    }

    /**
     * @return array{display_name: string, version: string, author: string, tab: string, description: string}|null null when its folder is gone
     */
    public function describe(string $name): ?array
    {
        $file = _PS_MODULE_DIR_ . $name . '/' . $name . '.php';
        if (!is_file($file)) {
            return null;
        }
        $parsed = $this->parse($name, $file);
        if (null === $parsed) {
            $parsed = $this->fromInstance($name);
        }

        return [
            'display_name' => self::text($parsed['displayName'] ?? null) ?: $name,
            'version' => self::text($parsed['version'] ?? null),
            'author' => self::text($parsed['author'] ?? null),
            'tab' => self::text($parsed['tab'] ?? null),
            'description' => self::text($parsed['description'] ?? null),
        ];
    }

    /**
     * Whether the module has a configuration page (a "Configure" button in the Module Manager).
     */
    public function isConfigurable(string $name): bool
    {
        try {
            $module = \Module::getInstanceByName($name);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('Module %s could not be loaded: %s', $name, $e->getMessage()));

            return false;
        }

        return $module instanceof \Module && method_exists($module, 'getContent');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parse(string $name, string $file): ?array
    {
        // Not in PrestaShop 9.0.0.
        if (!class_exists(ModuleParser::class)) {
            return null;
        }
        try {
            $parserClass = ModuleParser::class;
            $this->parser ??= new $parserClass();
            $parsed = $this->parser->parseModule($file);

            return '' !== self::text($parsed['version'] ?? null) ? $parsed : null;
        } catch (\Throwable $e) {
            $this->logger->info(sprintf('Module %s could not be parsed, loading it instead: %s', $name, $e->getMessage()));

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function fromInstance(string $name): array
    {
        try {
            $module = \Module::getInstanceByName($name);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('Module %s could not be loaded: %s', $name, $e->getMessage()));

            return [];
        }
        if (!$module instanceof \Module) {
            return [];
        }

        return [
            'displayName' => $module->displayName,
            'version' => $module->version,
            'author' => $module->author,
            'tab' => $module->tab,
            'description' => $module->description,
        ];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
