<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\TaxRepository;
use Mintfull\MintyMcpServer\CatalogStructure\TaxService;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\TaxRateResolver;
use Mintfull\MintyMcpServer\Tool\TaxTools;
use PHPUnit\Framework\MockObject\MockObject;

final class TaxToolsTest extends CatalogStructureTestCase
{
    private TaxRepository&MockObject $taxes;
    private TaxService&MockObject $service;
    private TaxTools $tools;

    protected function setUp(): void
    {
        parent::setUp();
        $this->taxes = $this->createMock(TaxRepository::class);
        $this->service = $this->createMock(TaxService::class);
        $this->tools = new TaxTools(
            $this->taxes,
            $this->service,
            $this->createStub(TaxRateResolver::class),
            $this->scope(),
            $this->languages(),
            $this->createStub(ModuleLogger::class)
        );
    }

    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $this->assertToolContracts($this->tools, [
            'taxes_list' => [Capability::TAX_RULES_READ, true, false, true],
            'tax_rules_group_get' => [Capability::TAX_RULES_READ, true, false, true],
            'tax_rules_group_create' => [Capability::TAX_RULES_CREATE, false, false, false],
        ]);
    }

    public function testListTaxes_PassesTheFiltersInTheLanguageAsked(): void
    {
        $this->taxes->expects(self::once())->method('taxes')->with(2, 'TVA', false)
            ->willReturn([['id_tax' => 1, 'name' => 'TVA FR 20%', 'rate' => 20.0, 'active' => false]]);

        $result = $this->call($this->tools, 'taxes_list', ['query' => 'TVA', 'active' => false, 'language' => 'en']);

        self::assertSame(1, $result['count']);
        self::assertSame('en', $result['language']);
    }

    public function testGetGroup_UnknownCountry_IsRefused(): void
    {
        $this->taxes->method('countryId')->willReturn(null);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Unknown country ISO code "QQ"');

        $this->call($this->tools, 'tax_rules_group_get', ['tax_rules_group_id' => 1, 'country' => 'QQ']);
    }

    public function testGetGroup_GroupOfAnotherShop_IsNotFound(): void
    {
        $this->taxes->method('group')->willReturn(null);

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No tax rules group #4 on this shop.');

        $this->call($this->tools, 'tax_rules_group_get', ['tax_rules_group_id' => 4]);
    }

    public function testCreateGroup_RulesNotAList_IsRefused(): void
    {
        $this->service->expects(self::never())->method('createGroup');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('rules must be an array of objects.');

        $this->call($this->tools, 'tax_rules_group_create', ['name' => 'FR 20', 'rules' => ['country' => 'FR']]);
    }

    public function testCreateGroup_InvalidRule_IsRefusedBeforeAnyWrite(): void
    {
        $this->service->method('parseRules')->willThrowException(new InvalidArgumentsException('rules[0].country: unknown country ISO code "XX".'));
        $this->service->expects(self::never())->method('createGroup');

        $this->expectException(InvalidArgumentsException::class);

        $this->call($this->tools, 'tax_rules_group_create', ['name' => 'FR 20', 'rules' => [['country' => 'XX', 'id_tax' => 1]]]);
    }

    public function testCreateGroup_AllShopsWithoutAuthority_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->service->method('parseRules')->willReturn([]);
        $this->service->expects(self::never())->method('createGroup');

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'tax_rules_group_create', ['name' => 'FR 20', 'all_shops' => true]);
    }
}
