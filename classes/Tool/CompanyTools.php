<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\CatalogStructure\BusinessAddress;
use Mintfull\MintyMcpServer\CatalogStructure\CompanyRepository;
use Mintfull\MintyMcpServer\CatalogStructure\CompanyService;
use Mintfull\MintyMcpServer\CatalogStructure\RemoteImage;
use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\CatalogStructure\TextInput;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\PrettyBlocks\MediaImporter;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Brands (manufacturers) with their addresses, and suppliers with their address: read, create,
 * edit, enable or disable, delete. The brand list itself is manufacturers_list.
 */
final class CompanyTools implements ToolProviderInterface
{
    private const BRAND = CompanyRepository::MANUFACTURER;
    private const SUPPLIER = CompanyRepository::SUPPLIER;

    /** Texts by language of each kind: property => whether it is HTML. */
    private const TEXTS = [
        self::BRAND => ['description' => true, 'short_description' => true, 'meta_title' => false, 'meta_description' => false],
        self::SUPPLIER => ['description' => true, 'meta_title' => false, 'meta_description' => false],
    ];
    private const MAX_LENGTH = ['meta_title' => 255, 'meta_description' => 512];
    private const LABELS = [self::BRAND => 'brand', self::SUPPLIER => 'supplier'];
    private const HINTS = [self::BRAND => 'Find the brand with manufacturers_list.', self::SUPPLIER => 'Find the supplier with suppliers_list.'];
    private const ADDRESS_HINT = 'Find the address with manufacturer_addresses_list.';
    private const SHARED = 'Name, status, texts, logo and addresses are shared by every shop of a %1$s: a change on a %1$s other shops also have '
        . 'is refused unless all_shops is true (tell the user which shops first), and your account must manage each of those shops.';

    public function __construct(
        private readonly CompanyRepository $companies,
        private readonly CompanyService $service,
        private readonly ShopScope $scope,
        private readonly TextInput $texts,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $companies = new CompanyRepository($db);

        return new self(
            $companies,
            new CompanyService($db, $companies, new RemoteImage(new MediaImporter())),
            new ShopScope(new ShopLinks($db)),
            new TextInput(new LanguageResolver()),
            $logger
        );
    }

    public function getTools(): array
    {
        return array_merge($this->brandTools(), $this->addressTools(), $this->supplierTools());
    }

    /**
     * @return list<ToolDefinition>
     */
    private function brandTools(): array
    {
        $shared = sprintf(self::SHARED, 'brand');

        return [
            new ToolDefinition(
                'manufacturer_get',
                'Brands: read one',
                'A brand with its status, its texts in every language (descriptions, SEO title and description), its logo, its addresses, '
                . 'the shops it is on and its number of products on this shop.',
                ['manufacturer_id' => Schema::id('Brand id (see manufacturers_list).')],
                ['manufacturer_id'],
                Capability::BRANDS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getCompany(self::BRAND, $args->requireInt('manufacturer_id', 1), $ctx)
            ),
            new ToolDefinition(
                'manufacturer_create',
                'Brands: create',
                'Create a brand on this shop (or on every shop with all_shops), disabled unless active is true. Plain-string texts fill every language; '
                . 'descriptions accept HTML (cleaned). Returns the existing brand when one already has that name. Ask the user to confirm the name first.',
                $this->companyProperties(self::BRAND, true),
                ['name'],
                Capability::BRANDS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createCompany(self::BRAND, $args, $ctx),
                readOnly: false,
                openWorld: true
            ),
            new ToolDefinition(
                'manufacturer_update',
                'Brands: edit, enable or disable',
                'Rename a brand, enable or disable it, change its texts (a plain string changes the language given in "language"), or its logo. '
                . 'Only the fields given change. ' . $shared,
                $this->companyProperties(self::BRAND, false),
                ['manufacturer_id'],
                Capability::BRANDS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateCompany(self::BRAND, $args, $ctx),
                readOnly: false,
                openWorld: true
            ),
            new ToolDefinition(
                'manufacturer_delete',
                'Brands: delete',
                'Delete a brand with its logo and addresses; its products stay, without a brand. Always run it first with dry_run true, tell the user '
                . 'how many products lose their brand and which vouchers lose their brand condition, and wait for their go. change_revert can usually '
                . 'recreate it with the same id (its products get it back, not its logo); its preview says when it cannot, for instance when a voucher '
                . 'condition named it. '
                . 'A brand other shops also have, or that vouchers of other shops are restricted to, is deleted there too: refused unless all_shops is true.',
                [
                    'manufacturer_id' => Schema::id('Brand id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.', true),
                    'all_shops' => Schema::boolean('Allow the deletion of a brand other shops also have (ask the user first).'),
                ],
                ['manufacturer_id'],
                Capability::BRANDS_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->deleteCompany(self::BRAND, $args->requireInt('manufacturer_id', 1), $args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return list<ToolDefinition>
     */
    private function addressTools(): array
    {
        $allShops = Schema::boolean('Allow the change on a brand other shops also have (ask the user first).');

        return [
            new ToolDefinition(
                'manufacturer_addresses_list',
                'Brands: list addresses',
                'Postal addresses of the brands of this shop (professional addresses, as Catalog > Brands & Suppliers > Brand addresses shows them).',
                ['manufacturer_id' => Schema::id('Only the addresses of this brand.')] + Schema::pagination(50, 200),
                [],
                Capability::BRANDS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listAddresses($args, $ctx)
            ),
            new ToolDefinition(
                'manufacturer_address_create',
                'Brands: add an address',
                'Add a postal address to a brand. Required: firstname, lastname, address1, city, country (and postcode, state or dni when the country asks for them). '
                . sprintf(self::SHARED, 'brand'),
                ['manufacturer_id' => Schema::id('Brand id.')] + BusinessAddress::properties(true) + ['all_shops' => $allShops],
                ['manufacturer_id', 'firstname', 'lastname', 'address1', 'city', 'country'],
                Capability::BRANDS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createAddress($args, $ctx),
                readOnly: false,
                idempotent: false,
                logArguments: false
            ),
            new ToolDefinition(
                'manufacturer_address_update',
                'Brands: edit an address',
                'Change a brand address: only the fields given change. ' . sprintf(self::SHARED, 'brand'),
                ['address_id' => Schema::id('Address id (see manufacturer_addresses_list).')] + BusinessAddress::properties(true) + ['all_shops' => $allShops],
                ['address_id'],
                Capability::BRANDS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateAddress($args, $ctx),
                readOnly: false,
                logArguments: false
            ),
            new ToolDefinition(
                'manufacturer_address_delete',
                'Brands: delete an address',
                'Delete a brand address. Run it first with dry_run true, show the user the address, and wait for their go.',
                [
                    'address_id' => Schema::id('Address id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.', true),
                    'all_shops' => $allShops,
                ],
                ['address_id'],
                Capability::BRANDS_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->deleteAddress($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return list<ToolDefinition>
     */
    private function supplierTools(): array
    {
        $shared = sprintf(self::SHARED, 'supplier');

        return [
            new ToolDefinition(
                'suppliers_list',
                'Suppliers: list',
                'Suppliers of this shop, by name, with their status and number of products on this shop.',
                [
                    'query' => Schema::string('Filter on the name.'),
                    'active' => Schema::boolean('true: enabled only; false: disabled only. Both when omitted.'),
                ] + Schema::pagination(50, 200),
                [],
                Capability::SUPPLIERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listSuppliers($args, $ctx)
            ),
            new ToolDefinition(
                'supplier_get',
                'Suppliers: read one',
                'A supplier with its status, texts in every language, address, logo, the shops it is on and its number of products on this shop.',
                ['supplier_id' => Schema::id('Supplier id (see suppliers_list).')],
                ['supplier_id'],
                Capability::SUPPLIERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getCompany(self::SUPPLIER, $args->requireInt('supplier_id', 1), $ctx)
            ),
            new ToolDefinition(
                'supplier_create',
                'Suppliers: create',
                'Create a supplier on this shop (or on every shop with all_shops) with its address, disabled unless active is true. Plain-string texts fill '
                . 'every language; the description accepts HTML (cleaned). Returns the existing supplier when one already has that name. '
                . 'Ask the user to confirm the name first.',
                $this->companyProperties(self::SUPPLIER, true),
                ['name', 'address'],
                Capability::SUPPLIERS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createCompany(self::SUPPLIER, $args, $ctx),
                readOnly: false,
                logArguments: false,
                openWorld: true
            ),
            new ToolDefinition(
                'supplier_update',
                'Suppliers: edit, enable or disable',
                'Rename a supplier, enable or disable it, change its texts (a plain string changes the language given in "language"), its address or its logo. '
                . 'Only the fields given change. ' . $shared,
                $this->companyProperties(self::SUPPLIER, false),
                ['supplier_id'],
                Capability::SUPPLIERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateCompany(self::SUPPLIER, $args, $ctx),
                readOnly: false,
                logArguments: false,
                openWorld: true
            ),
            new ToolDefinition(
                'supplier_delete',
                'Suppliers: delete',
                'Delete a supplier with its logo and address; its products stay, without this supplier. Always run it first with dry_run true, tell the '
                . 'user how many products it supplies and which vouchers lose their supplier condition, and wait for their go. change_revert can usually '
                . 'recreate it with the same id (its products get it back, not its logo); its preview says when it cannot, for instance when a voucher '
                . 'condition named it. '
                . 'A supplier other shops also have, or that vouchers of other shops are restricted to, is deleted there too: refused unless all_shops is true.',
                [
                    'supplier_id' => Schema::id('Supplier id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.', true),
                    'all_shops' => Schema::boolean('Allow the deletion of a supplier other shops also have (ask the user first).'),
                ],
                ['supplier_id'],
                Capability::SUPPLIERS_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->deleteCompany(self::SUPPLIER, $args->requireInt('supplier_id', 1), $args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getCompany(string $kind, int $id, AuthContext $ctx): array
    {
        $company = $this->load($kind, $id, $ctx);
        $result = [
            'id_' . $kind => $id,
            'name' => $company['name'],
            'active' => $company['active'],
            'date_add' => $company['date_add'],
            'date_upd' => $company['date_upd'],
            'translations' => $this->companies->texts($kind, $id, array_keys(self::TEXTS[$kind])),
            'logo_url' => $this->service->logoUrl($kind, $id),
            'products_count' => $this->companies->productsCount($kind, $id, $ctx->idShop),
            'shops' => $this->scope->describe($this->scope->links()->shopsOf($kind, $id)),
        ];
        if (self::BRAND === $kind) {
            $result['addresses'] = array_map(
                fn (int $idAddress): array => BusinessAddress::present($this->service->address($idAddress)),
                $this->companies->brandAddressIds($ctx->idShop, $id, 100, 0)
            );
        } else {
            $idAddress = $this->companies->supplierAddressId($id);
            $result['address'] = null === $idAddress ? null : BusinessAddress::present($this->service->address($idAddress));
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function createCompany(string $kind, Args $args, AuthContext $ctx): array
    {
        $name = trim($args->requireString('name', 64));
        $active = (bool) $args->bool('active', false);
        $texts = $this->readTexts($kind, $args, $ctx, null);
        $logo = $this->logoArgument($args);
        $address = self::SUPPLIER === $kind ? $this->addressArgument($args, true) : null;
        if (null !== $address) {
            $this->service->checkAddress($kind, $address);
        }
        $existing = $this->companies->nameTaken($kind, $name);
        if (null !== $existing) {
            return [
                'created' => false,
                'id_' . $kind => $existing,
                'on_this_shop' => $this->scope->links()->isOnShop($kind, $existing, $ctx->idShop),
                'note' => sprintf('A %s of that name already exists: it was not created again.', self::LABELS[$kind]),
            ];
        }
        $shops = $this->scope->creationShops($ctx, (bool) $args->bool('all_shops', false), self::LABELS[$kind]);

        $id = $this->service->create($kind, $name, $active, $texts, $shops);
        $result = ['created' => true, 'id_' . $kind => $id, 'active' => $active, 'shops' => $this->scope->describe($shops)];
        $warnings = [];
        if (null !== $address) {
            $warnings = array_merge($warnings, $this->step(fn () => $this->service->saveAddress($kind, $id, null, $address), 'its address', $kind, $id, $ctx));
        }
        if (null !== $logo) {
            $warnings = array_merge($warnings, $this->step(fn () => $this->service->setLogo($kind, $id, $logo, $ctx->idShop), 'its logo', $kind, $id, $ctx));
        }
        $this->log(sprintf('%s %d "%s" created on shops %s', ucfirst(self::LABELS[$kind]), $id, $name, implode(',', $shops)), $ctx, ['id_' . $kind => $id]);

        return $result + ([] === $warnings ? [] : ['warnings' => $warnings]);
    }

    /**
     * @return array<string, mixed>
     */
    private function updateCompany(string $kind, Args $args, AuthContext $ctx): array
    {
        $id = $args->requireInt($kind . '_id', 1);
        $before = $this->load($kind, $id, $ctx);
        $idLang = $this->texts->idLang($args, $ctx);
        $name = $args->has('name') ? trim($args->requireString('name', 64)) : null;
        $active = $args->bool('active');
        $texts = $this->readTexts($kind, $args, $ctx, $idLang);
        $logo = $this->logoArgument($args);
        $removeLogo = (bool) $args->bool('remove_logo', false);
        $address = self::SUPPLIER === $kind ? $this->addressArgument($args, false) : null;
        if (null === $name && null === $active && [] === $texts && null === $logo && !$removeLogo && null === $address) {
            throw new InvalidArgumentsException('Nothing to change: give name, active, texts, an address or a logo.');
        }
        if (null !== $logo && $removeLogo) {
            throw new InvalidArgumentsException('Give logo_url or remove_logo, not both.');
        }
        if (null !== $name) {
            $taken = $this->companies->nameTaken($kind, $name, $id);
            if (null !== $taken) {
                throw new InvalidArgumentsException(sprintf('%s #%d already has the name "%s".', ucfirst(self::LABELS[$kind]), $taken, $name), 'Pick another name.');
            }
        }
        $others = $this->scope->guardShared($kind, $id, $ctx, (bool) $args->bool('all_shops', false), self::LABELS[$kind], 'changing it');

        $previousTexts = $this->companies->texts($kind, $id, array_keys($texts));
        // Both writes are checked before either happens: the address with its country rules here,
        // the supplier with the core rules in update(), so that a refusal leaves both unchanged.
        $idAddress = null === $address ? null : $this->companies->supplierAddressId($id);
        if (null !== $address) {
            $this->service->checkAddress($kind, $address, $idAddress);
        }
        if (null !== $name || null !== $active || [] !== $texts) {
            $this->service->update($kind, $id, $ctx->idShop, $name, $active, $texts);
        }
        if (null !== $address) {
            $this->service->saveAddress($kind, $id, $idAddress, $address);
        }
        if ($removeLogo) {
            $this->service->deleteLogo($kind, $id);
        }
        $warnings = null === $logo ? [] : $this->step(fn () => $this->service->setLogo($kind, $id, $logo, $ctx->idShop), 'its logo', $kind, $id, $ctx);
        $this->log(sprintf('%s %d updated', ucfirst(self::LABELS[$kind]), $id), $ctx, ['id_' . $kind => $id]);

        return [
            'updated' => true,
            'id_' . $kind => $id,
            'previous' => ['name' => $before['name'], 'active' => $before['active'], 'translations' => $previousTexts],
            'other_shops' => $this->scope->describe($others),
        ] + ([] === $warnings ? [] : ['warnings' => $warnings]) + $this->getCompany($kind, $id, $ctx);
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteCompany(string $kind, int $id, Args $args, AuthContext $ctx): array
    {
        $dryRun = (bool) $args->bool('dry_run', true);
        $company = $this->load($kind, $id, $ctx);
        // The core delete strips this brand or supplier from the product restrictions of every voucher,
        // whatever its shops (CartRule::cleanProductRuleIntegrity): their shops must be managed too.
        $cartRules = $this->companies->cartRulesOn($kind, $id, $ctx->idLang);
        $others = $this->scope->guardShared(
            $kind,
            $id,
            $ctx,
            (bool) $args->bool('all_shops', false),
            self::LABELS[$kind],
            'deleting it',
            ShopScope::cartRuleShops($cartRules),
            'vouchers'
        );
        $report = [
            'id_' . $kind => $id,
            'name' => $company['name'],
            'products_count_this_shop' => $this->companies->productsCount($kind, $id, $ctx->idShop),
            'products_count_all_shops' => $this->companies->productsCount($kind, $id, null),
            'addresses' => self::BRAND === $kind ? count($this->companies->brandAddressIds($ctx->idShop, $id, 1000, 0)) : (null === $this->companies->supplierAddressId($id) ? 0 : 1),
            'catalog_price_rules_left_without_effect' => $this->companies->priceRulesOn($kind, $id),
            'cart_rules_losing_product_restriction' => $this->scope->describeCartRules($cartRules),
            'other_shops' => $this->scope->describe($others),
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report;
        }
        $report['addresses'] = $this->service->delete($kind, $id, $ctx->idShop, array_merge([$ctx->idShop], $others));
        $this->log(sprintf('%s %d "%s" deleted', ucfirst(self::LABELS[$kind]), $id, $company['name']), $ctx, ['id_' . $kind => $id]);

        return $report + ['deleted' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function listSuppliers(Args $args, AuthContext $ctx): array
    {
        $query = $args->string('query', null, 128);
        $active = $args->bool('active');

        return [
            'suppliers' => $this->companies->suppliers($ctx->idShop, $query, $active, $args->limit(50, 200), $args->offset()),
            'total' => $this->companies->suppliersCount($ctx->idShop, $query, $active),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listAddresses(Args $args, AuthContext $ctx): array
    {
        $idManufacturer = $args->int('manufacturer_id', null, 1);
        if (null !== $idManufacturer) {
            $this->load(self::BRAND, $idManufacturer, $ctx);
        }
        $addresses = [];
        foreach ($this->companies->brandAddressIds($ctx->idShop, $idManufacturer, $args->limit(50, 200), $args->offset()) as $idAddress) {
            $address = $this->service->address($idAddress);
            $addresses[] = ['id_manufacturer' => (int) $address->id_manufacturer] + BusinessAddress::present($address);
        }

        return ['addresses' => $addresses, 'count' => count($addresses)];
    }

    /**
     * @return array<string, mixed>
     */
    private function createAddress(Args $args, AuthContext $ctx): array
    {
        $idManufacturer = $args->requireInt('manufacturer_id', 1);
        $this->load(self::BRAND, $idManufacturer, $ctx);
        $values = $this->addressValues($args->all());
        $this->scope->guardShared(self::BRAND, $idManufacturer, $ctx, (bool) $args->bool('all_shops', false), 'brand', 'adding an address to it');

        $idAddress = $this->service->saveAddress(self::BRAND, $idManufacturer, null, $values);
        $this->log(sprintf('Address %d added to brand %d', $idAddress, $idManufacturer), $ctx, ['id_address' => $idAddress]);

        return ['created' => true, 'id_manufacturer' => $idManufacturer] + BusinessAddress::present($this->service->address($idAddress));
    }

    /**
     * @return array<string, mixed>
     */
    private function updateAddress(Args $args, AuthContext $ctx): array
    {
        $idAddress = $args->requireInt('address_id', 1);
        $idManufacturer = $this->brandOfAddress($idAddress, $ctx);
        $values = $this->addressValues($args->all());
        if ([] === $values) {
            throw new InvalidArgumentsException('Nothing to change: give at least one address field.');
        }
        $this->scope->guardShared(self::BRAND, $idManufacturer, $ctx, (bool) $args->bool('all_shops', false), 'brand', 'changing its address');

        $previous = BusinessAddress::present($this->service->address($idAddress));
        $this->service->saveAddress(self::BRAND, $idManufacturer, $idAddress, $values);
        $this->log(sprintf('Address %d of brand %d updated', $idAddress, $idManufacturer), $ctx, ['id_address' => $idAddress]);

        return ['updated' => true, 'id_manufacturer' => $idManufacturer, 'previous' => $previous] + BusinessAddress::present($this->service->address($idAddress));
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteAddress(Args $args, AuthContext $ctx): array
    {
        $idAddress = $args->requireInt('address_id', 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $idManufacturer = $this->brandOfAddress($idAddress, $ctx);
        $this->scope->guardShared(self::BRAND, $idManufacturer, $ctx, (bool) $args->bool('all_shops', false), 'brand', 'deleting its address');
        $report = ['id_manufacturer' => $idManufacturer, 'address' => BusinessAddress::present($this->service->address($idAddress)), 'dry_run' => $dryRun];
        if ($dryRun) {
            return $report;
        }
        $this->service->deleteAddress($idAddress);
        $this->log(sprintf('Address %d of brand %d deleted', $idAddress, $idManufacturer), $ctx, ['id_address' => $idAddress]);

        return $report + ['deleted' => true];
    }

    /**
     * @return array{id: int, name: string, active: bool, date_add: string, date_upd: string}
     */
    private function load(string $kind, int $id, AuthContext $ctx): array
    {
        $company = $this->companies->company($kind, $id);
        if (null === $company) {
            throw new NotFoundException(sprintf('No %s #%d.', self::LABELS[$kind], $id), self::HINTS[$kind]);
        }
        $this->scope->assertOnShop($kind, $id, $ctx, self::LABELS[$kind], self::HINTS[$kind]);

        return $company;
    }

    private function brandOfAddress(int $idAddress, AuthContext $ctx): int
    {
        $idManufacturer = $this->companies->brandOfAddress($idAddress);
        if (null === $idManufacturer) {
            throw new NotFoundException(sprintf('No brand address #%d.', $idAddress), self::ADDRESS_HINT);
        }
        $this->load(self::BRAND, $idManufacturer, $ctx);

        return $idManufacturer;
    }

    /**
     * Texts by language from the arguments, HTML cleaned and plain texts checked.
     *
     * @param int|null $idLang null for a creation (a plain string fills every language)
     *
     * @return array<string, array<int, string>>
     */
    private function readTexts(string $kind, Args $args, AuthContext $ctx, ?int $idLang): array
    {
        $texts = [];
        foreach (self::TEXTS[$kind] as $property => $isHtml) {
            $max = self::MAX_LENGTH[$property] ?? 0;
            $values = null === $idLang ? $this->texts->forCreation($args, $property, $ctx, $max) : $this->texts->forUpdate($args, $property, $ctx, $idLang, $max);
            if (null === $values) {
                continue;
            }
            if ($isHtml) {
                $values = $this->texts->html($values, $property, $ctx->idShop);
            } else {
                $this->texts->assertPlain($values, $property, $ctx->idShop);
            }
            $texts[$property] = $values;
        }

        return $texts;
    }

    private function logoArgument(Args $args): ?string
    {
        $logo = $args->string('logo_url', null, 2048);
        if (null === $logo) {
            return null;
        }
        RemoteImage::assertHttpsUrl(trim($logo), 'logo_url');

        return trim($logo);
    }

    /**
     * The "address" object of a supplier.
     *
     * @return array<string, mixed>|null
     */
    private function addressArgument(Args $args, bool $required): ?array
    {
        if (!$args->has('address')) {
            if ($required) {
                throw new InvalidArgumentsException('A supplier needs an address: give address with address1, city and country.', null, ['address' => 'required']);
            }

            return null;
        }
        $raw = $args->raw('address');
        if (!is_array($raw) || array_is_list($raw)) {
            throw new InvalidArgumentsException('address must be an object, e.g. {"address1": "...", "city": "...", "country": "FR"}.', null, ['address' => 'object expected']);
        }
        $values = $this->addressValues($raw);
        if ($required) {
            $missing = array_diff(['address1', 'city', 'country'], array_keys(array_filter($values, static fn (mixed $value): bool => is_string($value) && '' !== trim($value))));
            if ([] !== $missing) {
                throw new InvalidArgumentsException(sprintf('address is missing %s.', implode(', ', $missing)), null, ['address' => 'incomplete']);
            }
        }

        return $values;
    }

    /**
     * Only the address fields, unknown keys refused.
     *
     * @param array<array-key, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function addressValues(array $raw): array
    {
        $known = array_merge(array_keys(BusinessAddress::TEXT_FIELDS), ['country', 'state']);
        $values = [];
        foreach ($raw as $key => $value) {
            if (in_array($key, $known, true) && null !== $value) {
                $values[(string) $key] = $value;
            }
        }

        return $values;
    }

    /**
     * A step after the main object is saved (address, logo): a failure there keeps the object and says so.
     *
     * @return list<string>
     */
    private function step(callable $call, string $what, string $kind, int $id, AuthContext $ctx): array
    {
        try {
            $call();
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('%s %d saved without %s: %s', ucfirst(self::LABELS[$kind]), $id, $what, $e->getMessage()), [
                'id_shop' => $ctx->idShop,
                'id_' . $kind => $id,
            ]);
            $reason = $e instanceof ToolException ? ' ' . $e->getMessage() : '';

            return [sprintf('The %s was saved, but not %s.%s Fix it with the update tool, or in the back office.', self::LABELS[$kind], $what, $reason)];
        }

        return [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function companyProperties(string $kind, bool $creation): array
    {
        $properties = $creation ? [] : [$kind . '_id' => Schema::id(self::BRAND === $kind ? 'Brand id.' : 'Supplier id.')];
        $properties += [
            'name' => Schema::string('Name (64 characters at most, without < > ; = # { }).'),
            'active' => Schema::boolean($creation ? 'Enabled on the shop (default false).' : 'Enable (true) or disable (false).'),
            'description' => Schema::translatable('Description, HTML.'),
        ];
        if (self::BRAND === $kind) {
            $properties['short_description'] = Schema::translatable('Short description, HTML.');
        }
        $properties += [
            'meta_title' => Schema::translatable('Title in search engines.'),
            'meta_description' => Schema::translatable('Meta description.'),
        ];
        if (self::SUPPLIER === $kind) {
            $properties['address'] = [
                'type' => 'object',
                'description' => $creation ? 'Postal address: address1, city and country required.' : 'Postal address: only the fields given change.',
                'properties' => BusinessAddress::properties(false),
                'additionalProperties' => false,
            ];
        }
        $properties['logo_url'] = Schema::string('Logo: public https URL of a JPG, PNG, GIF or WebP image, copied onto the shop.');
        if (!$creation) {
            $properties['remove_logo'] = Schema::boolean('Remove the logo.');
            $properties['language'] = Schema::string('Language ISO code of plain-string texts. Defaults to the shop default language.');
            $properties['all_shops'] = Schema::boolean(sprintf('Allow the change on a %s other shops also have (ask the user first).', self::LABELS[$kind]));
        } else {
            $properties['all_shops'] = Schema::boolean('Create it on every shop (your account must manage them all).');
        }

        return $properties;
    }

    /**
     * @param array<string, int> $ids
     */
    private function log(string $message, AuthContext $ctx, array $ids): void
    {
        $this->logger->info($message, ['id_shop' => $ctx->idShop, 'id_employee' => (int) $ctx->employee->id] + $ids);
    }
}
