<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\CatalogStructure\TaxRepository;
use Mintfull\MintyMcpServer\CatalogStructure\TaxService;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\TaxRateResolver;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Taxes and tax rules groups (International > Taxes): the rates, what a group applies per
 * country, and the creation of a group. The groups a product can take are tax_rules_groups_list.
 */
final class TaxTools implements ToolProviderInterface
{
    private const MAX_RULES = 300;

    public function __construct(
        private readonly TaxRepository $taxes,
        private readonly TaxService $service,
        private readonly TaxRateResolver $rates,
        private readonly ShopScope $scope,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $taxes = new TaxRepository($db);

        return new self($taxes, new TaxService($taxes), new TaxRateResolver(), new ShopScope(new ShopLinks($db)), new LanguageResolver(), $logger);
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'taxes_list',
                'Taxes: list rates',
                'Taxes of International > Taxes > Taxes (name, rate, status): the source of the id_tax a tax rule applies. A product takes a tax rules group, '
                . 'never a tax: see tax_rules_groups_list. Also says whether taxes are enabled on the shop at all.',
                [
                    'query' => Schema::string('Filter on the name.'),
                    'active' => Schema::boolean('true: enabled only; false: disabled only. Both when omitted.'),
                    'language' => Schema::language(),
                ],
                [],
                Capability::TAX_RULES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listTaxes($args, $ctx)
            ),
            new ToolDefinition(
                'tax_rules_group_get',
                'Taxes: read a tax rules group',
                'A tax rules group of this shop with its rules per country (state, postcode range, tax and rate, behavior), its rate in the shop default '
                . 'country and the number of products of this shop that take it. Tells what a customer delivered abroad pays.',
                [
                    'tax_rules_group_id' => Schema::id('Group id (see tax_rules_groups_list).'),
                    'country' => Schema::string('Only the rules of this country (ISO code, e.g. "DE").'),
                    'language' => Schema::language(),
                ],
                ['tax_rules_group_id'],
                Capability::TAX_RULES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getGroup($args, $ctx)
            ),
            new ToolDefinition(
                'tax_rules_group_create',
                'Taxes: create a tax rules group',
                'Create a tax rules group on this shop (or on every shop with all_shops), with its rules per country. It is created disabled unless '
                . 'active is true (a disabled group is not offered on products). Not replayable: each call creates one more group, so check '
                . 'tax_rules_groups_list first. Ask the user to confirm the name, the countries and the taxes before calling.',
                [
                    'name' => Schema::string('Name, e.g. "FR Standard rate (20%)", 64 characters at most.'),
                    'active' => Schema::boolean('Enabled (default false).'),
                    'rules' => [
                        'type' => 'array',
                        'maxItems' => self::MAX_RULES,
                        'description' => 'One row per country (or state, or postcode range).',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'country' => Schema::string('Country ISO code, e.g. "FR".'),
                                'state' => Schema::string('State ISO code: only that state. Every state when omitted.'),
                                'zipcode' => Schema::string('Postcode or range, e.g. "20000-20999". Every postcode when omitted.'),
                                'id_tax' => Schema::integer('Tax applied (see taxes_list); 0 = no tax.', 0),
                                'behavior' => Schema::enum(TaxRepository::BEHAVIORS, 'With other rules for the same place: this_tax_only (default), combine, one_after_another.'),
                                'description' => Schema::string('Note, 100 characters at most.'),
                            ],
                            'required' => ['country', 'id_tax'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'all_shops' => Schema::boolean('Create it on every shop (your account must manage them all).'),
                ],
                ['name'],
                Capability::TAX_RULES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createGroup($args, $ctx),
                readOnly: false,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listTaxes(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
        $taxes = $this->taxes->taxes($idLang, $args->string('query', null, 128), $args->bool('active'));

        return [
            'taxes' => $taxes,
            'count' => count($taxes),
            'taxes_enabled' => (bool) \Configuration::get('PS_TAX', null, null, $ctx->idShop),
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getGroup(Args $args, AuthContext $ctx): array
    {
        $idGroup = $args->requireInt('tax_rules_group_id', 1);
        $idLang = $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
        $idCountry = null;
        $country = $args->string('country', null, 3);
        if (null !== $country) {
            $idCountry = (int) $this->taxes->countryId($country);
            if ($idCountry <= 0) {
                throw new InvalidArgumentsException(sprintf('Unknown country ISO code "%s".', $country), 'Use a two-letter ISO code, e.g. "DE".', ['country' => 'unknown']);
            }
        }
        $group = $this->loadGroup($idGroup, $ctx);
        $defaultCountry = (int) \Configuration::get('PS_COUNTRY_DEFAULT', null, null, $ctx->idShop);

        return $group + [
            'rules' => $this->taxes->rules($idGroup, $idLang, $idCountry),
            'rate_in_default_country' => $this->rates->rateForGroup($idGroup, $ctx->idShop),
            'default_country' => (string) \Country::getIsoById($defaultCountry),
            'products_count' => $this->taxes->productsCount($idGroup, $ctx->idShop),
            'taxes_enabled' => (bool) \Configuration::get('PS_TAX', null, null, $ctx->idShop),
            'language' => $this->languages->isoCode($idLang, $ctx->idShop),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createGroup(Args $args, AuthContext $ctx): array
    {
        $name = trim($args->requireString('name', 64));
        $active = $args->bool('active');
        $raw = $args->raw('rules') ?? [];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentsException('rules must be an array of objects.', null, ['rules' => 'array expected']);
        }
        if (count($raw) > self::MAX_RULES) {
            throw new InvalidArgumentsException(sprintf('At most %d rules per call.', self::MAX_RULES), null, ['rules' => 'too many']);
        }
        $rules = $this->service->parseRules($raw);
        $shops = $this->scope->creationShops($ctx, (bool) $args->bool('all_shops', false), 'tax rules group');

        $idGroup = $this->service->createGroup($name, (bool) $active, $rules, $shops);
        $this->logger->info(sprintf('Tax rules group %d "%s" created with %d rules', $idGroup, $name, count($rules)), [
            'id_shop' => $ctx->idShop,
            'id_employee' => (int) $ctx->employee->id,
            'id_tax_rules_group' => $idGroup,
        ]);
        $result = ['created' => true, 'shops' => $this->scope->describe($shops)] + $this->getGroup(new Args(['tax_rules_group_id' => $idGroup]), $ctx);
        if (null === $active) {
            $result['note'] = 'Created disabled, as the back office form does: set it active in International > Taxes > Tax rules to offer it on products.';
        }

        return $result;
    }

    /**
     * @return array{id_tax_rules_group: int, name: string, active: bool, date_add: string, date_upd: string}
     */
    private function loadGroup(int $idGroup, AuthContext $ctx): array
    {
        $group = $this->taxes->group($idGroup, $ctx->idShop);
        if (null === $group) {
            throw new NotFoundException(sprintf('No tax rules group #%d on this shop.', $idGroup), 'Find it with tax_rules_groups_list.');
        }

        return $group;
    }
}
