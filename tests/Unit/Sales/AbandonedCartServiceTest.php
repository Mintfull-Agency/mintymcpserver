<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Sales;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Sales\AbandonedCartFilter;
use Mintfull\MintyMcpServer\Sales\AbandonedCartService;
use Mintfull\MintyMcpServer\Sales\CartRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class AbandonedCartServiceTest extends TestCase
{
    private CartRepository&MockObject $repository;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(CartRepository::class);
    }

    public function testList_WithoutPersonalDataRight_MasksLastNameAndEmail(): void
    {
        $this->givenCarts();

        $result = $this->service()->list(null, null, 24, 'any', null, false, 1, 1, 20, 0);

        self::assertSame(
            ['customer_id' => 7, 'firstname' => 'Jeanne', 'lastname' => 'D.', 'email' => 'j***@e***.com', 'is_guest' => true],
            $result['carts'][0]['customer']
        );
        self::assertTrue($result['personal_data_masked']);
    }

    public function testList_WithPersonalDataRight_ShowsLastNameAndEmail(): void
    {
        $this->givenCarts();

        $result = $this->service()->list(null, null, 24, 'any', null, true, 1, 1, 20, 0);

        self::assertSame('Dupont', $result['carts'][0]['customer']['lastname']);
        self::assertSame('jeanne@example.com', $result['carts'][0]['customer']['email']);
        self::assertFalse($result['personal_data_masked']);
    }

    public function testList_AnonymousVisitorCart_HasNoCustomer(): void
    {
        $this->givenCarts();

        $result = $this->service()->list(null, null, 24, 'any', null, false, 1, 1, 20, 0);

        self::assertNull($result['carts'][1]['customer']);
    }

    public function testList_Lines_GiveUnitsAndEstimatedValue(): void
    {
        $this->givenCarts();

        $result = $this->service()->list(null, null, 24, 'any', null, false, 1, 1, 20, 0);

        self::assertSame(3, $result['carts'][0]['units']);
        self::assertSame(35.0, $result['carts'][0]['estimated_value_tax_excl']);
        self::assertSame([], $result['carts'][1]['products']);
        self::assertSame(120.5, $result['total_estimated_value_tax_excl']);
        self::assertSame([2, 9], [$result['returned'], $result['total_count']]);
    }

    public function testList_Age_SetsTheCutOffFromNow(): void
    {
        $this->repository->expects(self::once())->method('abandoned')
            ->with(self::callback(static fn (AbandonedCartFilter $filter): bool => '2026-11-18 12:00:00' === $filter->createdBefore
                && 'guest' === $filter->customerType
                && '2026-11-01 00:00:00' === $filter->from
                && '2026-11-20 23:59:59' === $filter->to))
            ->willReturn(['rows' => [], 'total' => 0]);
        $this->repository->method('lines')->willReturn([]);

        $this->service()->list('2026-11-01', '2026-11-20', 48, 'guest', null, false, 1, 1, 20, 0);
    }

    #[DataProvider('invalidArguments')]
    public function testList_InvalidArguments_AreRefused(int $age, string $customerType): void
    {
        $this->repository->expects(self::never())->method('abandoned');

        $this->expectException(InvalidArgumentsException::class);

        $this->service()->list(null, null, $age, $customerType, null, false, 1, 1, 20, 0);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function invalidArguments(): array
    {
        return [
            'age zero' => [0, 'any'],
            'age above a year' => [8761, 'any'],
            'unknown customer type' => [24, 'vip'],
        ];
    }

    private function givenCarts(): void
    {
        $this->repository->method('abandoned')->willReturn(['rows' => [
            ['id_cart' => '30', 'date_add' => '2026-11-15 10:00:00', 'date_upd' => '2026-11-15 10:05:00', 'id_customer' => '7',
                'firstname' => 'Jeanne', 'lastname' => 'Dupont', 'email' => 'jeanne@example.com', 'is_guest' => '1'],
            ['id_cart' => '29', 'date_add' => '2026-11-14 10:00:00', 'date_upd' => '2026-11-14 10:00:00', 'id_customer' => '0',
                'firstname' => null, 'lastname' => null, 'email' => null, 'is_guest' => null],
        ], 'total' => 9]);
        $this->repository->method('lines')->willReturn([
            30 => [
                ['id_product' => '5', 'id_product_attribute' => '0', 'quantity' => '2', 'name' => 'Mug', 'reference' => 'MUG', 'unit_price_tax_excl' => '10.000000'],
                ['id_product' => '6', 'id_product_attribute' => '12', 'quantity' => '1', 'name' => 'Tee', 'reference' => 'TEE-L', 'unit_price_tax_excl' => '15.000000'],
            ],
        ]);
        $this->repository->method('abandonedValue')->willReturn(120.5);
    }

    private function service(): AbandonedCartService
    {
        return new AbandonedCartService($this->repository, static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-11-20 12:00:00'));
    }
}
