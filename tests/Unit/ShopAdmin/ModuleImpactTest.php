<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\ShopAdmin\ModuleImpact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModuleImpactTest extends TestCase
{
    #[DataProvider('modules')]
    public function testOfDisabling_Module_NamesWhatTheShopLoses(string $name, int $expected): void
    {
        self::assertCount($expected, ModuleImpact::ofDisabling($name, ['ps_checkout', 'ps_wirepayment'], ['ps_checkout', 'colissimo']));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function modules(): array
    {
        return [
            'payment' => ['ps_wirepayment', 1],
            'payment and carrier' => ['ps_checkout', 2],
            'carrier' => ['colissimo', 1],
            'critical' => ['ps_facetedsearch', 1],
            'harmless' => ['ps_banner', 0],
        ];
    }
}
