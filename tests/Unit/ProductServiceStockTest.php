<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Catalog\ProductRemover;
use Mintfull\MintyMcpServer\Catalog\ProductTypeSwitch;
use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\ProductChanges;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Pricing\PriceGuard;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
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

        $service = new ProductService($catalog, $this->createStub(LanguageResolver::class), new TaxRateResolver(), new ProductTypeSwitch($catalog), $writer, $reader, new PriceGuard(new ModuleSettings(), $this->createStub(AuditLogRepository::class), $this->createStub(ModuleLogger::class)), $this->createStub(ProductRemover::class));

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('shared with Outlet (2)');

        $service->create(new ProductChanges([], ['name' => [1 => 'Chair']], null, null, null, null, 5), 1, 1, new \Employee(), false);
    }

    public function testUpdate_ConfirmedPriceChangeRefusedLaterByTheStock_LeavesNoOverrideInTheAuditLog(): void
    {
        // 30 -> 90 (+200 %) confirmed, but the product has combinations: the quantity is refused afterwards.
        \Product::$prices = [47 => 30.0];
        \Product::$withCombinations = true;
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::never())->method('add');

        try {
            $this->updateService($audit)->update(47, new ProductChanges(['price' => 90.0], [], null, null, null, null, 5), 1, 1, new \Employee(), false, $this->call(true));
            self::fail('The quantity should be refused.');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString('has combinations', $e->getMessage());
        } finally {
            \Product::$prices = [];
            \Product::$withCombinations = false;
        }
    }

    public function testUpdate_PriceChangeAboveTheLimitNotConfirmed_IsRefusedFirst(): void
    {
        \Product::$prices = [47 => 30.0];
        $audit = $this->createMock(AuditLogRepository::class);
        $audit->expects(self::never())->method('add');

        try {
            $this->updateService($audit)->update(47, new ProductChanges(['price' => 90.0], [], null, null, null, null, null), 1, 1, new \Employee(), false, $this->call(false));
            self::fail('The price change should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('would change by 200 %', $e->getMessage());
        } finally {
            \Product::$prices = [];
        }
    }

    private function updateService(AuditLogRepository $audit): ProductService
    {
        $catalog = $this->createStub(CatalogRepository::class);
        $catalog->method('productExistsInShop')->willReturn(true);
        $catalog->method('productShopIds')->willReturn([1]);
        $guard = new PriceGuard(new ModuleSettings(), $audit, $this->createStub(ModuleLogger::class));

        return new ProductService($catalog, $this->createStub(LanguageResolver::class), new TaxRateResolver(), new ProductTypeSwitch($catalog), $this->createStub(StockWriter::class), $this->createStub(StockService::class), $guard, $this->createStub(ProductRemover::class));
    }

    private function call(bool $confirmed): GuardedCall
    {
        $context = new AuthContext(
            new Token(1, 5, 1, 'test', 'mcp_test', Capability::cases(), [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(5),
            1,
            1,
            new AccessReport(Capability::cases(), []),
            '127.0.0.1'
        );

        return new GuardedCall('product_update', $context, $confirmed);
    }

    public function testCreate_NoQuantity_DoesNotLookAtTheSharedStock(): void
    {
        $catalog = $this->createStub(CatalogRepository::class);
        $reader = $this->createMock(StockService::class);
        $reader->expects(self::never())->method('otherShops');

        $service = new ProductService($catalog, $this->createStub(LanguageResolver::class), new TaxRateResolver(), new ProductTypeSwitch($catalog), $this->createStub(StockWriter::class), $reader, new PriceGuard(new ModuleSettings(), $this->createStub(AuditLogRepository::class), $this->createStub(ModuleLogger::class)), $this->createStub(ProductRemover::class));

        // Stops on the missing name, before any write: enough to see the stock was not consulted.
        $this->expectException(InvalidArgumentsException::class);
        $service->create(new ProductChanges([], [], null, null, null, null, null), 1, 1, new \Employee(), false);
    }
}
