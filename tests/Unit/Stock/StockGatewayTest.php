<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Stock;

use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Stock\StockGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class StockGatewayTest extends TestCase
{
    private ModuleLogger&MockObject $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(ModuleLogger::class);
        \Configuration::$values['PS_STOCK_MVT_INC_EMPLOYEE_EDITION'] = 11;
        \Configuration::$values['PS_STOCK_MVT_DEC_EMPLOYEE_EDITION'] = 12;
    }

    protected function tearDown(): void
    {
        unset(\Configuration::$values['PS_STOCK_MVT_INC_EMPLOYEE_EDITION'], \Configuration::$values['PS_STOCK_MVT_DEC_EMPLOYEE_EDITION']);
    }

    public function testApplyDelta_WithTheSymfonyContainer_LetsTheCoreSaveTheMovement(): void
    {
        $gateway = $this->gateway(coreSaves: true);
        $gateway->expects(self::once())->method('updateQuantity')
            ->with(5, 7, 3, 1, true, ['id_stock_mvt_reason' => 11, 'id_shop' => 1])
            ->willReturn(true);
        $gateway->expects(self::once())->method('syncPhysicalQuantity')->with(5, 1);
        $gateway->expects(self::never())->method('addMovement');

        self::assertTrue($gateway->applyDelta(5, 7, 3, 1, $this->employee()));
    }

    /**
     * The MCP endpoint is a front controller: without a booted Symfony kernel the core changes the
     * quantity but skips the movement, so the change would leave no trace.
     *
     * @param array{0: int, 1: int, 2: int} $expected sign, physical quantity, reason
     */
    #[DataProvider('deltas')]
    public function testApplyDelta_WithoutTheSymfonyContainer_SavesTheMovementItself(int $delta, array $expected): void
    {
        $gateway = $this->gateway(coreSaves: false);
        $gateway->expects(self::once())->method('updateQuantity')
            ->with(5, 7, $delta, 1, false, self::anything())
            ->willReturn(true);
        $gateway->method('stockId')->willReturn(40);
        $saved = null;
        $gateway->expects(self::once())->method('addMovement')->willReturnCallback(
            static function (\StockMvt $movement) use (&$saved): bool {
                $saved = $movement;

                return true;
            }
        );

        self::assertTrue($gateway->applyDelta(5, 7, $delta, 1, $this->employee()));
        self::assertInstanceOf(\StockMvt::class, $saved);
        self::assertSame(40, $saved->id_stock);
        self::assertSame($expected, [$saved->sign, $saved->physical_quantity, $saved->id_stock_mvt_reason]);
        self::assertSame([9, 'Ada', 'Lovelace'], [$saved->id_employee, $saved->employee_firstname, $saved->employee_lastname]);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $saved->date_add);
    }

    /**
     * @return array<string, array{int, array{0: int, 1: int, 2: int}}>
     */
    public static function deltas(): array
    {
        return [
            'increase' => [3, [1, 3, 11]],
            'decrease' => [-4, [-1, 4, 12]],
        ];
    }

    public function testApplyDelta_MovementRefused_ReportsItAndLogs(): void
    {
        $gateway = $this->gateway(coreSaves: false);
        $gateway->method('updateQuantity')->willReturn(true);
        $gateway->method('stockId')->willReturn(40);
        $gateway->method('addMovement')->willThrowException(new \PrestaShopException('Property StockMvt->employee_lastname is not valid'));
        $this->logger->expects(self::once())->method('error')->with(self::stringContains('movement could not be saved'));

        self::assertFalse($gateway->applyDelta(5, 7, 3, 1, $this->employee()));
    }

    public function testApplyDelta_NoStockLine_ReportsTheMissingMovement(): void
    {
        $gateway = $this->gateway(coreSaves: false);
        $gateway->method('updateQuantity')->willReturn(true);
        $gateway->method('stockId')->willReturn(0);
        $gateway->expects(self::never())->method('addMovement');
        $this->logger->expects(self::once())->method('error');

        self::assertFalse($gateway->applyDelta(5, 7, 3, 1, $this->employee()));
    }

    public function testApplyDelta_CoreRefusal_ThrowsWithoutSyncNorMovement(): void
    {
        $gateway = $this->gateway(coreSaves: false);
        $gateway->method('updateQuantity')->willReturn(false);
        $gateway->expects(self::never())->method('syncPhysicalQuantity');
        $gateway->expects(self::never())->method('addMovement');

        $this->expectException(ToolException::class);

        $gateway->applyDelta(5, 7, 3, 1, $this->employee());
    }

    private function gateway(bool $coreSaves): StockGateway&MockObject
    {
        $gateway = $this->getMockBuilder(StockGateway::class)
            ->setConstructorArgs([$this->logger])
            ->onlyMethods(['coreSavesMovements', 'updateQuantity', 'syncPhysicalQuantity', 'stockId', 'addMovement', 'lineQuantity', 'writeLineQuantity'])
            ->getMock();
        $gateway->method('coreSavesMovements')->willReturn($coreSaves);

        return $gateway;
    }

    public function testSetLineQuantity_PackOrPackedProduct_WritesTheLineOnlyWithTheMovementOfTheDifference(): void
    {
        // StockAvailable::updateQuantity() would move the products of a pack, or the packs of a product, with it.
        $gateway = $this->gateway(coreSaves: true);
        $gateway->method('lineQuantity')->with(5, 7, 2)->willReturn(4);
        $gateway->expects(self::never())->method('updateQuantity');
        $gateway->expects(self::once())->method('writeLineQuantity')->with(5, 7, 10, 2);
        $gateway->expects(self::once())->method('syncPhysicalQuantity')->with(5, 2);
        $gateway->method('stockId')->willReturn(40);
        $saved = null;
        $gateway->expects(self::once())->method('addMovement')->willReturnCallback(
            static function (\StockMvt $movement) use (&$saved): bool {
                $saved = $movement;

                return true;
            }
        );

        self::assertTrue($gateway->setLineQuantity(5, 7, 10, 2, $this->employee()));
        self::assertInstanceOf(\StockMvt::class, $saved);
        self::assertSame([1, 6, 11], [$saved->sign, $saved->physical_quantity, $saved->id_stock_mvt_reason]);
    }

    public function testSetLineQuantity_SameQuantity_WritesNothing(): void
    {
        $gateway = $this->gateway(coreSaves: false);
        $gateway->method('lineQuantity')->willReturn(10);
        $gateway->expects(self::never())->method('writeLineQuantity');
        $gateway->expects(self::never())->method('addMovement');

        self::assertTrue($gateway->setLineQuantity(5, 7, 10, 2, $this->employee()));
    }

    private function employee(): \Employee
    {
        $employee = new \Employee();
        $employee->id = 9;
        $employee->firstname = 'Ada';
        $employee->lastname = 'Lovelace';

        return $employee;
    }
}
