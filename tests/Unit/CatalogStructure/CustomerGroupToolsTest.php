<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\CustomerGroupRepository;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Tool\CustomerGroupTools;

final class CustomerGroupToolsTest extends CatalogStructureTestCase
{
    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $tools = new CustomerGroupTools($this->createStub(CustomerGroupRepository::class), $this->languages());

        $this->assertToolContracts($tools, ['customer_groups_list' => [Capability::CUSTOMER_GROUPS_READ, true, false, true]]);
    }

    public function testWithDefaults_GroupHoldingSeveralRoles_ListsThemAll(): void
    {
        $groups = [['id_group' => 1, 'name' => 'Visiteur'], ['id_group' => 3, 'name' => 'Client'], ['id_group' => 4, 'name' => 'Pro']];

        $result = CustomerGroupTools::withDefaults($groups, ['visitors' => 1, 'guests' => 3, 'customers' => 3]);

        self::assertSame([['visitors'], ['guests', 'customers'], []], array_column($result, 'default_for'));
    }

    public function testCustomerScope_SharedCustomers_CountsTheShopGroup(): void
    {
        self::assertSame(' AND c.`id_shop_group` = 2', CustomerGroupRepository::customerScope(1, 2, true));
        self::assertSame(' AND c.`id_shop` = 1', CustomerGroupRepository::customerScope(1, 2, false));
    }
}
