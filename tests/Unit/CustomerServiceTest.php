<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Service\CustomerService;
use PHPUnit\Framework\TestCase;

final class CustomerServiceTest extends TestCase
{
    public function testSearch_WithoutPersonalData_MasksAndDisablesPersonalSearch(): void
    {
        $repository = $this->createMock(CustomerRepository::class);
        $repository->expects(self::once())
            ->method('search')
            ->with(self::anything(), 1, 20, 0, false)
            ->willReturn(['total' => 1, 'rows' => [$this->row()]]);

        $result = (new CustomerService($repository))->search([], 1, 20, 0, false);

        self::assertTrue($result['personal_data_masked']);
        self::assertSame('D.', $result['customers'][0]['lastname']);
        self::assertSame('j***@e***.com', $result['customers'][0]['email']);
    }

    public function testSearch_WithPersonalData_ReturnsClearValues(): void
    {
        $repository = $this->createMock(CustomerRepository::class);
        $repository->expects(self::once())
            ->method('search')
            ->with(self::anything(), 1, 20, 0, true)
            ->willReturn(['total' => 1, 'rows' => [$this->row()]]);

        $result = (new CustomerService($repository))->search([], 1, 20, 0, true);

        self::assertSame('Doe', $result['customers'][0]['lastname']);
        self::assertSame('jane@example.com', $result['customers'][0]['email']);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        return [
            'id_customer' => 5, 'firstname' => 'Jane', 'lastname' => 'Doe', 'email' => 'jane@example.com', 'company' => '',
            'is_guest' => 0, 'active' => 1, 'newsletter' => 0, 'optin' => 0, 'id_default_group' => 3,
            'date_add' => '2026-01-01 10:00:00', 'valid_orders' => 2, 'total_spent' => '120.456',
        ];
    }
}
