<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Catalog\ProductTypeSwitch;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\ProductChanges;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Service\ProductService;
use Mintfull\MintyMcpServer\Service\TaxRateResolver;
use Mintfull\MintyMcpServer\Stock\StockService;
use Mintfull\MintyMcpServer\Stock\StockWriter;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use PHPUnit\Framework\TestCase;

/**
 * product_create with a quantity: the shared stock rules of stock_set_quantity apply before
 * anything is created, so that a refused stock never leaves a product behind.
 */
final class ProductServiceStockTest extends TestCase
{
    public function testCreate_QuantityOnSharedStockWithoutAllShops_IsRefusedBeforeCreating(): void
    {
        $catalog = $this->createMock(CatalogRepository::class);
        $catalog->expects(self::never())->method(self::anything());
        $writer = $this->createMock(StockWriter::class);
        $writer->expects(self::never())->method('setQuantity');
        $reader = $this->createStub(StockService::class);
        $reader->method('otherShops')->willReturn([['id' => 2, 'name' => 'Outlet']]);

        $service = new ProductService($catalog, $this->createStub(LanguageResolver::class), new TaxRateResolver(), new ProductTypeSwitch($catalog), $writer, $reader, new PriceGuard(new ModuleSettings(), $this->createStub(AuditLogRepository::class), $this->createStub(ModuleLogger::class)));

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('shared with Outlet (2)');

        $service->create(new ProductChanges([], ['name' => [1 => 'Chair']], null, null, null, null, 5), 1, 1, new \Employee(), false);
    }

    public function testCreate_NoQuantity_DoesNotLookAtTheSharedStock(): void
    {
        $catalog = $this->createStub(CatalogRepository::class);
        $reader = $this->createMock(StockService::class);
        $reader->expects(self::never())->method('otherShops');

        $service = new ProductService($catalog, $this->createStub(LanguageResolver::class), new TaxRateResolver(), new ProductTypeSwitch($catalog), $this->createStub(StockWriter::class), $reader, new PriceGuard(new ModuleSettings(), $this->createStub(AuditLogRepository::class), $this->createStub(ModuleLogger::class)));

        // Stops on the missing name, before any write: enough to see the stock was not consulted.
        $this->expectException(InvalidArgumentsException::class);
        $service->create(new ProductChanges([], [], null, null, null, null, null), 1, 1, new \Employee(), false);
    }
}
