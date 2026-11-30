<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\CarrierLister;
use Mintfull\MintyMcpServer\Order\CarrierRepository;

final class CarrierListerTest extends OrderTestCase
{
    public function testList_Carriers_CarryZonesShopsAndCostMethod(): void
    {
        \Configuration::$values['PS_SHOP_NAME'] = 'My shop';
        $repository = $this->createMock(CarrierRepository::class);
        $repository->expects(self::once())->method('carriers')->with(1, 1, true)->willReturn([
            self::carrier(1, '0', ['shipping_method' => 3, 'is_free' => 1]),
            self::carrier(2, 'Colissimo', ['is_module' => 1, 'external_module_name' => 'colissimo', 'range_behavior' => 1]),
        ]);
        $repository->method('zones')->with([1, 2])->willReturn([2 => ['Europe', 'France']]);
        $repository->method('shops')->willReturn([1 => ['Main'], 2 => ['Main', 'Outlet']]);

        $result = (new CarrierLister($repository))->list(1, 1, true);

        self::assertSame(2, $result['count']);
        self::assertSame('My shop', $result['carriers'][0]['name']);
        self::assertSame('free', $result['carriers'][0]['shipping_method']);
        self::assertSame([], $result['carriers'][0]['zones']);
        self::assertSame(['Europe', 'France'], $result['carriers'][1]['zones']);
        self::assertSame(['Main', 'Outlet'], $result['carriers'][1]['shops']);
        self::assertSame('colissimo', $result['carriers'][1]['module']);
        self::assertSame('disabled', $result['carriers'][1]['out_of_range']);
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function carrier(int $id, string $name, array $overrides = []): array
    {
        return $overrides + [
            'id_carrier' => $id, 'id_reference' => $id, 'name' => $name, 'url' => '', 'active' => 1, 'is_free' => 0, 'is_module' => 0,
            'external_module_name' => '', 'shipping_method' => 1, 'range_behavior' => 0, 'shipping_handling' => 1, 'position' => 0,
            'max_weight' => 0, 'grade' => 0, 'delay' => '48h',
        ];
    }
}
