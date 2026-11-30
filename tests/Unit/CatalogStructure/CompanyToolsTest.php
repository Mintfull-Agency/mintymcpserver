<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\CompanyRepository;
use Mintfull\MintyMcpServer\CatalogStructure\CompanyService;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Tool\CompanyTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class CompanyToolsTest extends CatalogStructureTestCase
{
    private CompanyRepository&MockObject $companies;
    private CompanyService&MockObject $service;
    private CompanyTools $tools;

    protected function setUp(): void
    {
        parent::setUp();
        $this->companies = $this->createMock(CompanyRepository::class);
        $this->service = $this->createMock(CompanyService::class);
        $this->tools = new CompanyTools($this->companies, $this->service, $this->scope(), $this->texts(), $this->createStub(ModuleLogger::class));
        $this->companies->method('company')->willReturnCallback(
            static fn (string $kind, int $id): ?array => 2 === $id
                ? ['id' => 2, 'name' => 'Acme', 'active' => true, 'date_add' => '2026-01-01 00:00:00', 'date_upd' => '2026-01-01 00:00:00']
                : null
        );
        $this->companies->method('brandAddressIds')->willReturn([]);
    }

    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $this->assertToolContracts($this->tools, [
            'manufacturer_get' => [Capability::BRANDS_READ, true, false, true],
            'manufacturer_create' => [Capability::BRANDS_CREATE, false, false, true],
            'manufacturer_update' => [Capability::BRANDS_UPDATE, false, false, true],
            'manufacturer_delete' => [Capability::BRANDS_DELETE, false, true, false],
            'manufacturer_addresses_list' => [Capability::BRANDS_READ, true, false, true],
            'manufacturer_address_create' => [Capability::BRANDS_CREATE, false, false, false],
            'manufacturer_address_update' => [Capability::BRANDS_UPDATE, false, false, true],
            'manufacturer_address_delete' => [Capability::BRANDS_DELETE, false, true, false],
            'suppliers_list' => [Capability::SUPPLIERS_READ, true, false, true],
            'supplier_get' => [Capability::SUPPLIERS_READ, true, false, true],
            'supplier_create' => [Capability::SUPPLIERS_CREATE, false, false, true],
            'supplier_update' => [Capability::SUPPLIERS_UPDATE, false, false, true],
            'supplier_delete' => [Capability::SUPPLIERS_DELETE, false, true, false],
        ]);
    }

    public function testGetTools_AddressWrites_AreNotLoggedInTheAudit(): void
    {
        foreach (['manufacturer_address_create', 'manufacturer_address_update', 'supplier_create', 'supplier_update'] as $name) {
            self::assertFalse($this->tool($this->tools, $name)->logArguments, $name);
        }
    }

    public function testGetManufacturer_BrandOfAnotherShop_IsNotFound(): void
    {
        $this->shops['manufacturer:2'] = [2];

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No brand #2 on this shop.');

        $this->call($this->tools, 'manufacturer_get', ['manufacturer_id' => 2]);
    }

    public function testCreateManufacturer_DisabledByDefault_WithCleanedTexts(): void
    {
        $this->service->expects(self::once())->method('create')
            ->with('manufacturer', 'Acme Outdoor', false, ['meta_title' => [1 => 'Acme', 2 => 'Acme']], [1])
            ->willReturn(12);
        $this->service->expects(self::never())->method('setLogo');

        $result = $this->call($this->tools, 'manufacturer_create', ['name' => 'Acme Outdoor', 'meta_title' => 'Acme']);

        self::assertSame(12, $result['id_manufacturer']);
        self::assertFalse($result['active']);
    }

    public function testCreateManufacturer_ExistingName_ReturnsItWithoutCreating(): void
    {
        $this->companies->method('nameTaken')->willReturn(2);
        $this->service->expects(self::never())->method('create');

        $result = $this->call($this->tools, 'manufacturer_create', ['name' => 'acme']);

        self::assertFalse($result['created']);
        self::assertSame(2, $result['id_manufacturer']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidCreations')]
    public function testCreateManufacturer_InvalidArguments_AreRefusedBeforeAnyWrite(array $arguments, string $message): void
    {
        $this->service->expects(self::never())->method('create');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->call($this->tools, 'manufacturer_create', $arguments + ['name' => 'Acme Outdoor']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidCreations(): array
    {
        return [
            'logo over http' => [['logo_url' => 'http://example.com/logo.png'], 'logo_url must be an absolute https URL'],
            'logo as a local path' => [['logo_url' => '/var/www/img/logo.png'], 'logo_url must be an absolute https URL'],
            'tags in a meta title' => [['meta_title' => '<b>Acme</b>'], 'meta_title (fr) is plain text'],
            'name too long' => [['name' => str_repeat('a', 65)], 'cannot exceed 64 characters'],
        ];
    }

    public function testUpdateManufacturer_SharedBrandWithoutAllShops_IsRefused(): void
    {
        $this->shops['manufacturer:2'] = [1, 2];
        $this->service->expects(self::never())->method('update');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The brand #2 is also on Outlet (2)');

        $this->call($this->tools, 'manufacturer_update', ['manufacturer_id' => 2, 'active' => false]);
    }

    public function testUpdateManufacturer_LogoAndRemoveLogo_AreRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('not both');

        $this->call($this->tools, 'manufacturer_update', ['manufacturer_id' => 2, 'logo_url' => 'https://example.com/l.png', 'remove_logo' => true]);
    }

    public function testUpdateManufacturer_LogoFails_KeepsTheChangeAndWarnsWithoutInternals(): void
    {
        $this->service->expects(self::once())->method('update')->with('manufacturer', 2, 1, null, false, []);
        $this->service->method('setLogo')->willThrowException(new \RuntimeException('curl error on 10.0.0.1'));

        $result = $this->call($this->tools, 'manufacturer_update', ['manufacturer_id' => 2, 'active' => false, 'logo_url' => 'https://example.com/l.png']);

        self::assertTrue($result['updated']);
        self::assertStringContainsString('but not its logo', $result['warnings'][0]);
        self::assertStringNotContainsString('10.0.0.1', $result['warnings'][0]);
    }

    public function testDeleteManufacturer_DryRun_ReportsTheProducts(): void
    {
        $this->companies->method('productsCount')->willReturnCallback(static fn (string $kind, int $id, ?int $idShop): int => null === $idShop ? 30 : 20);
        $this->service->expects(self::never())->method('delete');

        $result = $this->call($this->tools, 'manufacturer_delete', ['manufacturer_id' => 2]);

        self::assertTrue($result['dry_run']);
        self::assertSame(20, $result['products_count_this_shop']);
        self::assertSame(30, $result['products_count_all_shops']);
    }

    public function testDeleteManufacturer_Confirmed_Deletes(): void
    {
        $this->service->expects(self::once())->method('delete')->with('manufacturer', 2, 1, [1])->willReturn(1);

        $result = $this->call($this->tools, 'manufacturer_delete', ['manufacturer_id' => 2, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
        self::assertSame(1, $result['addresses']);
    }

    public function testDeleteManufacturer_VoucherOfAShopTheEmployeeCannotManage_IsForbiddenEvenInDryRun(): void
    {
        // The brand is only on shop 1, but a voucher of shop 2 is restricted to it: the core delete rewrites that voucher.
        \Shop::$multistore = true;
        $this->companies->method('cartRulesOn')->with('manufacturer', 2, 1)->willReturn([
            ['id_cart_rule' => 40, 'name' => 'Acme -10%', 'shops' => [2]],
        ]);
        $this->service->expects(self::never())->method('delete');

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'manufacturer_delete', ['manufacturer_id' => 2, 'all_shops' => true]);
    }

    public function testDeleteSupplier_UnrestrictedVoucher_IsAConflictWithoutAllShops(): void
    {
        $this->companies->method('cartRulesOn')->with('supplier', 2, 1)->willReturn([
            ['id_cart_rule' => 41, 'name' => 'Supplier week', 'shops' => [1, 2]],
        ]);
        $this->service->expects(self::never())->method('delete');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('is used by vouchers of Outlet (2)');

        $this->call($this->tools, 'supplier_delete', ['supplier_id' => 2, 'dry_run' => false], true);
    }

    public function testDeleteManufacturer_DryRunWithVouchers_ListsThemWithTheirShops(): void
    {
        $this->companies->method('cartRulesOn')->willReturn([
            ['id_cart_rule' => 40, 'name' => 'Acme -10%', 'shops' => [1]],
            ['id_cart_rule' => 41, 'name' => 'Acme everywhere', 'shops' => [1, 2]],
        ]);
        $this->service->expects(self::never())->method('delete');

        $result = $this->call($this->tools, 'manufacturer_delete', ['manufacturer_id' => 2, 'all_shops' => true], true);

        self::assertSame([
            ['id_cart_rule' => 40, 'name' => 'Acme -10%', 'shops' => [['id_shop' => 1, 'name' => 'Main']]],
            ['id_cart_rule' => 41, 'name' => 'Acme everywhere', 'shops' => [['id_shop' => 1, 'name' => 'Main'], ['id_shop' => 2, 'name' => 'Outlet']]],
        ], $result['cart_rules_losing_product_restriction']);
        self::assertSame([['id_shop' => 2, 'name' => 'Outlet']], $result['other_shops']);
    }

    public function testDeleteManufacturer_VoucherOfThisShopOnly_DeletesWithoutAllShops(): void
    {
        $this->companies->method('cartRulesOn')->willReturn([['id_cart_rule' => 40, 'name' => 'Acme -10%', 'shops' => [1]]]);
        $this->service->expects(self::once())->method('delete')->with('manufacturer', 2, 1, [1])->willReturn(0);

        $result = $this->call($this->tools, 'manufacturer_delete', ['manufacturer_id' => 2, 'dry_run' => false]);

        self::assertTrue($result['deleted']);
    }

    public function testUpdateAddress_NotABrandAddress_IsNotFound(): void
    {
        $this->companies->method('brandOfAddress')->willReturn(null);
        $this->service->expects(self::never())->method('saveAddress');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No brand address #8.');

        $this->call($this->tools, 'manufacturer_address_update', ['address_id' => 8, 'city' => 'Lyon']);
    }

    public function testCreateSupplier_WithoutAddress_IsRefused(): void
    {
        $this->service->expects(self::never())->method('create');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('A supplier needs an address');

        $this->call($this->tools, 'supplier_create', ['name' => 'Grossiste']);
    }

    public function testCreateSupplier_IncompleteAddress_IsRefused(): void
    {
        $this->service->expects(self::never())->method('create');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('address is missing city, country');

        $this->call($this->tools, 'supplier_create', ['name' => 'Grossiste', 'address' => ['address1' => '1 rue de la Paix']]);
    }

    public function testCreateSupplier_ChecksTheAddressThenSavesIt(): void
    {
        $address = ['address1' => '1 rue de la Paix', 'city' => 'Lyon', 'country' => 'FR', 'postcode' => '69001'];
        $this->service->expects(self::once())->method('checkAddress')->with('supplier', $address);
        $this->service->method('create')->willReturn(4);
        $this->service->expects(self::once())->method('saveAddress')->with('supplier', 4, null, $address);

        $result = $this->call($this->tools, 'supplier_create', ['name' => 'Grossiste', 'address' => $address, 'active' => true]);

        self::assertSame(4, $result['id_supplier']);
        self::assertArrayNotHasKey('warnings', $result);
    }

    public function testListSuppliers_PassesTheFilters(): void
    {
        $this->companies->expects(self::once())->method('suppliers')->with(1, 'gros', true, 50, 0)->willReturn([]);
        $this->companies->method('suppliersCount')->willReturn(0);

        $result = $this->call($this->tools, 'suppliers_list', ['query' => 'gros', 'active' => true]);

        self::assertSame(0, $result['total']);
    }

    public function testUpdateSupplier_SupplierRefused_LeavesTheAddressUnchanged(): void
    {
        $this->companies->method('supplierAddressId')->willReturn(12);
        $this->service->expects(self::once())->method('checkAddress')->with('supplier', ['city' => 'Lyon'], 12);
        $this->service->method('update')->willThrowException(new InvalidArgumentsException('Some values were refused by PrestaShop: meta_title is invalid.'));
        $this->service->expects(self::never())->method('saveAddress');

        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools, 'supplier_update', ['supplier_id' => 2, 'meta_title' => 'Fournisseur', 'address' => ['city' => 'Lyon']]);
    }

    public function testUpdateSupplier_AddressRefused_LeavesTheSupplierUnchanged(): void
    {
        $this->service->method('checkAddress')->willThrowException(new InvalidArgumentsException('The address is incomplete: postcode is required for this country.'));
        $this->service->expects(self::never())->method('update');
        $this->service->expects(self::never())->method('saveAddress');

        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools, 'supplier_update', ['supplier_id' => 2, 'name' => 'Acme SA', 'address' => ['country' => 'FR']]);
    }
}
