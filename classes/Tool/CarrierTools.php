<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Order\CarrierLister;
use Mintfull\MintyMcpServer\Order\CarrierRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Carriers of the shop (Shipping > Carriers), read only.
 */
final class CarrierTools implements ToolProviderInterface
{
    public function __construct(
        private readonly CarrierLister $carriers,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new CarrierLister(new CarrierRepository($db)), new LanguageResolver());
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'carriers_list',
                'List carriers',
                'Lists the carriers of this shop as Shipping > Carriers shows them (read only): id, name, transit time, enabled, free, how the cost '
                . 'is computed, tracking URL, zones served and shops. Disabled carriers are included unless active is given. The carriers ticked '
                . 'on products are read and changed with catalog_find_products and catalog_update_products (add_carriers, set_carriers...).',
                [
                    'active' => Schema::boolean('Only enabled (true) or only disabled (false) carriers.'),
                    'language' => Schema::language(),
                ],
                [],
                Capability::CARRIERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->carriers->list(
                    $ctx->idShop,
                    $this->languages->resolveIdLang($args->string('language', null, 5), $ctx->idShop, $ctx->idLang),
                    $args->bool('active')
                )
            ),
        ];
    }
}
