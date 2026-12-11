<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\ShopAdmin\CacheClearer;
use Mintfull\MintyMcpServer\ShopAdmin\CacheSettings;
use Mintfull\MintyMcpServer\ShopAdmin\ShopDirectory;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Advanced Parameters > Performance: read the cache settings, clear the cache.
 *
 * The caches belong to the whole installation: clearing them on a multistore installation
 * clears them for every shop, so it needs all_shops and an employee who manages them all.
 */
final class CacheTools implements ToolProviderInterface, PromptProviderInterface
{
    public function __construct(
        private readonly CacheSettings $settings,
        private readonly CacheClearer $clearer,
        private readonly ShopDirectory $shops,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new CacheSettings(), new CacheClearer($logger), new ShopDirectory($db), $logger);
    }

    public function getPrompts(): array
    {
        return [
            new PromptDefinition(
                'shop_cache_maintenance',
                'Cache: check and clear the cache',
                'Check how the shop caches and clear the cache when changes do not show.',
                [],
                [Capability::CACHE_READ],
                static fn (array $arguments, AuthContext $ctx): string => "Check the cache of the shop.\n\n"
                    . "RULES\n"
                    . "- Read the settings first with cache_get_status and explain each warning in plain words.\n"
                    . "- Clearing the cache slows the storefront while it rebuilds: only suggest it when a change does not show, once, never as a reflex.\n"
                    . "- Run cache_clear with dry_run true first, tell me the impact and wait for my go.\n"
                    . "- The performance settings themselves are changed in the back office, not here.\n"
            ),
        ];
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'cache_get_status',
                'Cache: read the performance settings',
                'Settings of Advanced Parameters > Performance for this shop: Smarty (template compilation, cache), debug mode and overrides, '
                . 'CCC (combined CSS and JavaScript, Apache optimization), media servers and the caching system, with warnings on what slows the '
                . 'storefront or should not stay on in production. Read only: these settings are changed in the back office.',
                [],
                [],
                Capability::CACHE_READ,
                fn (Args $args, AuthContext $ctx): array => $this->settings->read($ctx->idShop)
            ),
            new ToolDefinition(
                'cache_clear',
                'Cache: clear the cache',
                'Clear the caches as the "Clear cache" button of Advanced Parameters > Performance: Symfony, Smarty templates, XML, CSS and '
                . 'JavaScript files combined by CCC, and the class index. Use it when a change does not show on the storefront, not as a reflex: '
                . 'the shop is slower until the caches rebuild. Run it first with dry_run true (the default), tell the user the impact and wait for their go. '
                . 'On a multistore installation it clears every shop and needs all_shops true.',
                [
                    'all_shops' => Schema::boolean('Required (true) on a multistore installation: the cache is shared by every shop.'),
                    'dry_run' => Schema::boolean('true (default): explain the impact only, nothing is cleared.', true),
                ],
                [],
                Capability::CACHE_CLEAR,
                fn (Args $args, AuthContext $ctx): array => $this->clear($args, $ctx),
                readOnly: false,
                destructive: true
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clear(Args $args, AuthContext $ctx): array
    {
        $dryRun = (bool) $args->bool('dry_run', true);
        $allShops = (bool) $args->bool('all_shops', false);
        $shops = $this->shops->names();
        $others = array_values(array_diff(array_keys($shops), [$ctx->idShop]));
        ShopAuthority::assertManagesAll(array_merge([$ctx->idShop], $others), $ctx->employee, 'cache');
        if ([] !== $others && !$allShops) {
            throw new ConflictException(
                sprintf('The cache is shared by every shop of this installation (%s): clearing it slows them all down for a while.', implode(', ', $shops)),
                'Tell the user, then call again with all_shops true if they agree.'
            );
        }
        $report = [
            'caches' => CacheClearer::STEPS,
            'shops' => array_values($shops),
            'impact' => 'Pages of the storefront and the back office are slower until the caches rebuild (several seconds for the first pages); '
                . 'back-office requests wait while the Symfony cache is removed, as with the back-office button. '
                . 'Memcached / APCu data is not cleared, as with the back-office button. Settings, data and modules are not touched.',
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report;
        }

        $result = $this->clearer->clearAll();
        $this->logger->info('Caches cleared through ' . $result['through'], [
            'id_shop' => $ctx->idShop,
            'id_employee' => (int) $ctx->employee->id,
        ]);

        return ['cleared' => true, 'caches' => $result['steps'], 'through' => $result['through']] + $report;
    }
}
