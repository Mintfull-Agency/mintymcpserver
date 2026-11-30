<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\CatalogStructure\CustomerGroupRepository;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Customer groups of the shop: the id_group that prices, catalog price rules and customers use.
 */
final class CustomerGroupTools implements ToolProviderInterface
{
    /** Configuration key => role of the group. */
    private const DEFAULTS = ['PS_UNIDENTIFIED_GROUP' => 'visitors', 'PS_GUEST_GROUP' => 'guests', 'PS_CUSTOMER_GROUP' => 'customers'];

    public function __construct(
        private readonly CustomerGroupRepository $groups,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new CustomerGroupRepository($db), new LanguageResolver());
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'customer_groups_list',
                'Customer groups: list',
                'Customer groups of this shop with their discount (%), price display (tax included or excluded), whether prices are shown, '
                . 'their number of members, and the groups used for visitors, guests and registered customers.',
                ['query' => Schema::string('Filter on the name.'), 'language' => Schema::language()],
                [],
                Capability::CUSTOMER_GROUPS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listGroups($args, $ctx)
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listGroups(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
        $shop = new \Shop($ctx->idShop);
        $shopGroup = $shop->getGroup();
        $scope = CustomerGroupRepository::customerScope($ctx->idShop, (int) $shopGroup->id, (bool) $shopGroup->share_customer);
        $groups = $this->groups->groups($ctx->idShop, $idLang, $args->string('query', null, 128), $scope);

        return [
            'groups' => self::withDefaults($groups, self::defaultGroups($ctx->idShop)),
            'count' => count($groups),
            'customer_groups_enabled' => (bool) \Configuration::get('PS_GROUP_FEATURE_ACTIVE', null, null, $ctx->idShop),
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
        ];
    }

    /**
     * @return array<string, int> role => group id
     */
    private static function defaultGroups(int $idShop): array
    {
        $result = [];
        foreach (self::DEFAULTS as $key => $role) {
            $result[$role] = (int) \Configuration::get($key, null, null, $idShop);
        }

        return $result;
    }

    /**
     * Adds to each group the roles it holds (visitors, guests, customers).
     *
     * @param list<array<string, mixed>> $groups
     * @param array<string, int> $defaults role => group id
     *
     * @return list<array<string, mixed>>
     */
    public static function withDefaults(array $groups, array $defaults): array
    {
        return array_map(static fn (array $group): array => $group + [
            'default_for' => array_keys(array_filter($defaults, static fn (int $id): bool => $id === $group['id_group'])),
        ], $groups);
    }
}
