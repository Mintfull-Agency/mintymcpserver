<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Hook;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Module;

/**
 * Block types registered on the shop, by code.
 */
class BlockCatalog
{
    public const MODULE = 'prettyblocks';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $definitions = null;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        if (null !== $this->definitions) {
            return $this->definitions;
        }
        if (!self::isAvailable()) {
            throw new ToolException(
                'PrettyBlocks is not enabled on this shop.',
                'Install and enable the PrettyBlocks module on this shop, or use the other tools.'
            );
        }

        // Same collection as PrettyBlocksModel::getBlocksAvailable(), without its editor formatting.
        $modules = Hook::exec('ActionRegisterBlock', [], null, true);

        $this->definitions = [];
        foreach (is_array($modules) ? $modules : [] as $blocks) {
            if (!is_array($blocks)) {
                continue;
            }
            foreach (isset($blocks['code']) ? [$blocks] : $blocks as $block) {
                if (is_array($block) && !empty($block['code']) && is_string($block['code'])) {
                    $this->definitions[$block['code']] = $block;
                }
            }
        }
        ksort($this->definitions);

        return $this->definitions;
    }

    /**
     * Whether the PrettyBlocks module is installed and enabled on the current shop: the
     * PrettyBlocks tools are only registered then.
     */
    public static function isAvailable(): bool
    {
        return Module::isInstalled(self::MODULE) && Module::isEnabled(self::MODULE);
    }

    /**
     * @return array<string, mixed> empty when the type is not registered
     */
    public function get(string $code): array
    {
        return $this->all()[$code] ?? [];
    }
}
