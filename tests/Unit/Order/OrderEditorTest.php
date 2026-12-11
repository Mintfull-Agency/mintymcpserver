<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Order\CoreOrderCommands;
use Mintfull\MintyMcpServer\Order\OrderEditor;
use Mintfull\MintyMcpServer\Order\OrderEditRepository;
use Mintfull\MintyMcpServer\Order\OrderTextValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class OrderEditorTest extends OrderTestCase
{
    private OrderEditRepository&MockObject $repository;
    private CoreOrderCommands&MockObject $core;
    private OrderTextValidator&MockObject $texts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createMock(OrderEditRepository::class);
        $this->core = $this->createMock(CoreOrderCommands::class);
        $this->texts = $this->createMock(OrderTextValidator::class);
        $this->texts->method('isName')->willReturn(true);
        $this->texts->method('isCleanText')->willReturn(true);
    }

    public function testSetCarrier_CarrierNotDeliveringTheOrder_IsRefusedWithTheChoices(): void
    {
        $this->givenOrder();
        $this->repository->method('shipments')->willReturn([self::shipment(4, 2, 'Colissimo')]);
        $this->inspector->method('deliveryScope')->willReturn(['id_zone' => 1, 'groups' => [3]]);
        $this->repository->method('carrierChoices')->willReturn([['id_carrier' => 2, 'name' => 'Colissimo'], ['id_carrier' => 5, 'name' => 'DPD']]);
        $this->core->expects(self::never())->method('changeCarrier');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('#2 Colissimo, #5 DPD');

        $this->editor()->setCarrier(7, 9, null, 1, 1, self::employee());
    }

    public function testSetCarrier_SameCarrier_ChangesNothing(): void
    {
        $this->givenOrder();
        $this->repository->method('shipments')->willReturn([self::shipment(4, 2, 'Colissimo')]);
        $this->core->expects(self::never())->method('changeCarrier');

        $result = $this->editor()->setCarrier(7, 2, null, 1, 1, self::employee());

        self::assertFalse($result['changed']);
    }

    public function testSetCarrier_SeveralShipmentsWithoutChoice_IsRefused(): void
    {
        $this->givenOrder();
        $this->repository->method('shipments')->willReturn([self::shipment(4, 2, 'Colissimo'), self::shipment(5, 2, 'Colissimo')]);

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('2 shipments');

        $this->editor()->setCarrier(7, 5, null, 1, 1, self::employee());
    }

    public function testSetCarrier_AvailableCarrier_KeepsTheTrackingNumber(): void
    {
        $this->givenOrder();
        $this->repository->method('shipments')->willReturn([self::shipment(4, 2, 'Colissimo', 'TRACK1')]);
        $this->inspector->method('deliveryScope')->willReturn(['id_zone' => 1, 'groups' => [3]]);
        $this->repository->method('carrierChoices')->willReturn([['id_carrier' => 5, 'name' => 'DPD']]);
        $this->core->expects(self::once())->method('changeCarrier')->with(7, 4, 5, 'TRACK1');

        $result = $this->editor()->setCarrier(7, 5, null, 1, 1, self::employee());

        self::assertTrue($result['changed']);
        self::assertSame(['id_carrier' => 5, 'name' => 'DPD'], $result['carrier']);
    }

    public function testSetAddress_AddressOfAnotherCustomer_ListsTheirAddressesMasked(): void
    {
        $this->givenOrder();
        $this->repository->method('customerAddresses')->willReturn([self::address(10), self::address(11)]);
        $this->core->expects(self::never())->method('changeDeliveryAddress');

        try {
            $this->editor()->setAddress(7, 'delivery', 99, 1, 1, self::employee(), false);
            self::fail('Expected a refusal');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString('#10 (France), #11 (France)', $e->getMessage());
            self::assertStringNotContainsString('Rue', $e->getMessage());
        }
    }

    public function testSetAddress_RefusedWithPersonalData_KeepsTheAddressesOutOfTheMessage(): void
    {
        // The message of a refusal is written to the audit log: no street, postcode or city, even with personal_data.read.
        $this->givenOrder();
        $this->repository->method('customerAddresses')->willReturn([self::address(10)]);

        try {
            $this->editor()->setAddress(7, 'delivery', 99, 1, 1, self::employee(), true);
            self::fail('Expected a refusal');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString('#10 (France)', $e->getMessage());
            foreach (['Rue de la Paix', '75002', 'Paris', 'Doe'] as $personal) {
                self::assertStringNotContainsString($personal, $e->getMessage());
            }
            self::assertStringContainsString('address_list', (string) $e->hint());
        }
    }

    public function testSetAddress_WithoutPersonalData_AnswersOnlyIdAndCountry(): void
    {
        $this->givenOrder();
        $this->repository->method('customerAddresses')->willReturn([self::address(10), self::address(11)]);
        $this->core->expects(self::once())->method('changeInvoiceAddress')->with(7, 11);

        $result = $this->editor()->setAddress(7, 'invoice', 11, 1, 1, self::employee(), false);

        self::assertSame(['id_address' => 11, 'country' => 'France'], $result['address']);
        self::assertTrue($result['personal_data_masked']);
    }

    public function testSetAddress_WithPersonalData_AnswersTheAddress(): void
    {
        $this->givenOrder();
        $this->repository->method('customerAddresses')->willReturn([self::address(11)]);

        $result = $this->editor()->setAddress(7, 'delivery', 11, 1, 1, self::employee(), true);

        self::assertSame('1 Rue de la Paix', $result['address']['address1']);
    }

    public function testWrite_OrderOfAShopTheEmployeeCannotManage_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->givenOrder(['id_shop' => 2]);
        $this->core->expects(self::never())->method('generateInvoice');

        $this->expectException(ForbiddenException::class);

        $this->editor()->generateInvoice(7, 1, self::employee());
    }

    public function testWrite_OrderNotInThisShop_IsNotFound(): void
    {
        $orders = $this->createMock(\Mintfull\MintyMcpServer\Repository\OrderRepository::class);
        $orders->method('isVisibleInShop')->willReturn(false);
        $this->orders = $orders;

        $this->expectException(NotFoundException::class);

        $this->editor()->generateInvoice(7, 1, self::employee());
    }

    public function testAddPayment_InvalidMethod_IsRefusedBeforeLoadingTheOrder(): void
    {
        $texts = $this->createMock(OrderTextValidator::class);
        $texts->method('isName')->willReturn(false);
        $this->inspector->expects(self::never())->method('facts');

        $this->expectException(InvalidArgumentsException::class);

        (new OrderEditor($this->locator(), $this->repository, $this->core, $texts))
            ->addPayment(7, 10.0, 'Bank <script>', null, null, null, null, 1, self::employee());
    }

    public function testAddPayment_SeveralInvoicesWithoutChoice_IsRefused(): void
    {
        $this->givenOrder(['has_invoice' => true]);
        $this->repository->method('invoices')->willReturn([self::invoice(1, 1), self::invoice(2, 2)]);
        $this->core->expects(self::never())->method('addPayment');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('several invoices');

        $this->editor()->addPayment(7, 10.0, 'Bank transfer', null, null, null, null, 1, self::employee());
    }

    public function testAddPayment_UnknownCurrency_IsRefused(): void
    {
        $this->givenOrder();
        $this->repository->method('activeCurrencyId')->willReturn(null);
        $this->core->expects(self::never())->method('addPayment');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('"XYZ" is not an active currency');

        $this->editor()->addPayment(7, 10.0, 'Bank transfer', 'XYZ', null, null, null, 1, self::employee());
    }

    public function testAddPayment_SingleInvoice_IsPickedAndRemainingComputed(): void
    {
        $this->givenOrder(['has_invoice' => true, 'total_paid_real' => 50.0]);
        $this->repository->method('invoices')->willReturn([self::invoice(3, 1)]);
        $this->core->expects(self::once())->method('addPayment')
            ->with(7, '2026-11-20 10:00:00', 'Bank transfer', '10.000000', 1, 5, 3, 'VIR-1');

        $result = $this->editor()->addPayment(7, 10.0, 'Bank transfer', null, '2026-11-20 10:00:00', 'VIR-1', null, 1, self::employee());

        self::assertSame(3, $result['id_order_invoice']);
        self::assertSame(10.0, $result['remaining']);
    }

    /**
     * @param array{string, ?float} $discount type, value
     */
    #[DataProvider('invalidDiscounts')]
    public function testAddDiscount_InvalidValue_IsRefused(array $discount): void
    {
        $this->core->expects(self::never())->method('addDiscount');

        $this->expectException(InvalidArgumentsException::class);

        $this->editor()->addDiscount(7, 'Gesture', $discount[0], $discount[1], null, 1, self::employee());
    }

    /**
     * @return array<string, array{array{string, ?float}}>
     */
    public static function invalidDiscounts(): array
    {
        return [
            'percent above 100' => [['percent', 120.0]],
            'percent without value' => [['percent', null]],
            'amount at zero' => [['amount_tax_incl', 0.0]],
            'free shipping with a value' => [['free_shipping', 5.0]],
        ];
    }

    public function testAddDiscount_Amount_IsSentAsTheCoreAmountType(): void
    {
        $this->givenOrder();
        $this->repository->method('lastOrderCartRuleId')->willReturn(3);
        $this->repository->method('discounts')->willReturn([['id_order_cart_rule' => 4, 'id_cart_rule' => 9, 'id_order_invoice' => 0, 'name' => 'Gesture', 'value' => 5, 'value_tax_excl' => 4.17, 'free_shipping' => 0]]);
        $this->core->expects(self::once())->method('addDiscount')->with(7, 'Gesture', 'amount', '5.000000', null);

        $result = $this->editor()->addDiscount(7, 'Gesture', 'amount_tax_incl', 5.0, null, 1, self::employee());

        self::assertSame(4, $result['discount']['id_order_cart_rule']);
    }

    public function testAddPayment_DryRun_ChecksAndRecordsNothing(): void
    {
        $this->givenOrder(['has_invoice' => true, 'total_paid_real' => 50.0]);
        $this->repository->method('invoices')->willReturn([self::invoice(3, 1)]);
        $this->core->expects(self::never())->method('addPayment');

        $result = $this->editor()->addPayment(7, 10.0, 'Bank transfer', null, null, null, null, 1, self::employee(), true);

        self::assertTrue($result['dry_run']);
        self::assertSame(3, $result['id_order_invoice']);
        self::assertSame(10.0, $result['amount']);
        self::assertSame(10.0, $result['remaining']);
        self::assertStringContainsString('dry_run=false', $result['note']);
    }

    public function testAddDiscount_DryRun_ChecksAndAddsNothing(): void
    {
        $this->givenOrder();
        $this->core->expects(self::never())->method('addDiscount');

        $result = $this->editor()->addDiscount(7, 'Gesture', 'percent', 10.0, null, 1, self::employee(), true);

        self::assertTrue($result['dry_run']);
        self::assertSame('percent', $result['type']);
        self::assertSame(10.0, $result['value']);
    }

    public function testAddDiscount_DryRunWithInvalidValue_IsStillRefused(): void
    {
        $this->core->expects(self::never())->method('addDiscount');

        $this->expectException(InvalidArgumentsException::class);

        $this->editor()->addDiscount(7, 'Gesture', 'percent', 120.0, null, 1, self::employee(), true);
    }

    public function testDeleteDiscount_UnknownDiscount_IsNotFound(): void
    {
        $this->givenOrder();
        $this->repository->method('discounts')->willReturn([]);
        $this->core->expects(self::never())->method('deleteDiscount');

        $this->expectException(NotFoundException::class);

        $this->editor()->deleteDiscount(7, 4, 1, self::employee());
    }

    public function testGenerateInvoice_InvoicesDisabled_IsRefused(): void
    {
        \Configuration::$values['PS_INVOICE'] = 0;
        $this->givenOrder();
        $this->core->expects(self::never())->method('generateInvoice');

        $this->expectException(ConflictException::class);

        $this->editor()->generateInvoice(7, 1, self::employee());
    }

    public function testSetInvoiceNote_InvoiceOfAnotherOrder_IsRefused(): void
    {
        $this->givenOrder(['has_invoice' => true]);
        $this->repository->method('invoices')->willReturn([self::invoice(3, 1)]);
        $this->core->expects(self::never())->method('setInvoiceNote');

        $this->expectException(InvalidArgumentsException::class);

        $this->editor()->setInvoiceNote(7, 99, 'Thanks', 1, self::employee());
    }

    public function testResendStatusEmail_StatusWithoutEmail_IsRefused(): void
    {
        $this->givenOrder();
        $this->repository->method('history')->willReturn([self::history(1, 2, false)]);
        $this->core->expects(self::never())->method('resendStatusEmail');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('sends no email');

        $this->editor()->resendStatusEmail(7, 1, 1, self::employee());
    }

    public function testResendStatusEmail_CurrentStatus_ResendsItsLastLine(): void
    {
        $this->givenOrder();
        $this->repository->method('history')->willReturn([self::history(1, 2, true), self::history(2, 3, true), self::history(3, 2, true)]);
        $this->core->expects(self::once())->method('resendStatusEmail')->with(7, 2, 3);

        self::assertTrue($this->editor()->resendStatusEmail(7, 1, 1, self::employee())['sent']);
    }

    public function testLineEdits_VersionWithShipments_AreRefused(): void
    {
        $this->core->method('canEditLines')->willReturn(false);

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('only the back office');

        $this->editor()->deleteProduct(7, 1, true, 1, self::employee());
    }

    public function testDeleteProduct_DryRun_WritesNothing(): void
    {
        $this->core->method('canEditLines')->willReturn(true);
        $this->givenOrder();
        $this->repository->method('lines')->willReturn([self::line(1), self::line(2)]);
        $this->core->expects(self::never())->method('deleteProduct');

        $result = $this->editor()->deleteProduct(7, 2, true, 1, self::employee());

        self::assertTrue($result['dry_run']);
        self::assertSame(2, $result['would_delete']['id_order_detail']);
    }

    public function testDeleteProduct_LastLine_IsRefused(): void
    {
        $this->core->method('canEditLines')->willReturn(true);
        $this->givenOrder();
        $this->repository->method('lines')->willReturn([self::line(1)]);

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('last product');

        $this->editor()->deleteProduct(7, 1, false, 1, self::employee());
    }

    public function testAddProduct_ShippedOrder_IsRefused(): void
    {
        $this->core->method('canEditLines')->willReturn(true);
        $this->givenOrder(['shipped' => true]);
        $this->core->expects(self::never())->method('addProduct');

        $this->expectException(ConflictException::class);

        $this->editor()->addProduct(7, 5, 0, 1, 10.0, null, null, false, 1, self::employee());
    }

    public function testAddProduct_PriceTaxExcludedOnly_WorksOutTheTaxIncludedOne(): void
    {
        $this->core->method('canEditLines')->willReturn(true);
        $this->givenOrder();
        $this->inspector->method('product')->willReturn(['exists' => true, 'has_combinations' => false, 'combination_ok' => true, 'name' => 'Mug']);
        $this->inspector->method('productTaxRate')->willReturn(20.0);
        $this->repository->method('lines')->willReturn([self::line(1)]);
        $this->core->expects(self::once())->method('addProduct')->with(7, 5, 0, 12.0, 10.0, 2, null, false);

        self::assertTrue($this->editor()->addProduct(7, 5, 0, 2, 10.0, null, null, false, 1, self::employee())['added']);
    }

    public function testAddProduct_ProductNotSoldByTheOrderShop_IsNotFound(): void
    {
        $this->core->method('canEditLines')->willReturn(true);
        $this->givenOrder(['id_shop' => 2]);
        $this->inspector->expects(self::once())->method('product')->with(5, 0, 1, 2)
            ->willReturn(['exists' => false, 'has_combinations' => false, 'combination_ok' => false, 'name' => '']);
        $this->core->expects(self::never())->method('addProduct');

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('in the shop of this order');

        $this->editor()->addProduct(7, 5, 0, 1, 10.0, null, null, false, 1, self::employee());
    }

    public function testUpdateProduct_ZeroQuantity_PointsToDelete(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('removes the line');

        $this->editor()->updateProduct(7, 1, 0, null, null, null, 1, self::employee());
    }

    public function testUpdateProduct_TaxIncludedBelowTaxExcluded_IsRefused(): void
    {
        $this->core->method('canEditLines')->willReturn(true);
        $this->givenOrder();
        $this->repository->method('lines')->willReturn([self::line(1)]);
        $this->core->expects(self::never())->method('updateProduct');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('below unit_price_tax_excl');

        $this->editor()->updateProduct(7, 1, null, 20.0, 10.0, null, 1, self::employee());
    }

    public function testUpdateProduct_SameValues_ChangesNothing(): void
    {
        $this->core->method('canEditLines')->willReturn(true);
        $this->givenOrder();
        $this->repository->method('lines')->willReturn([self::line(1)]);
        $this->core->expects(self::never())->method('updateProduct');

        self::assertFalse($this->editor()->updateProduct(7, 1, 2, null, null, null, 1, self::employee())['changed']);
    }

    private function editor(): OrderEditor
    {
        return new OrderEditor($this->locator(), $this->repository, $this->core, $this->texts);
    }

    /**
     * @return array<string, mixed>
     */
    private static function shipment(int $id, int $idCarrier, string $carrier, string $tracking = ''): array
    {
        return ['id_order_carrier' => $id, 'id_carrier' => $idCarrier, 'carrier' => $carrier, 'id_order_invoice' => 0, 'weight' => 1, 'shipping_cost_tax_excl' => 8.33, 'shipping_cost_tax_incl' => 10, 'tracking_number' => $tracking, 'date_add' => '2026-11-01 10:00:00'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function address(int $id): array
    {
        return ['id_address' => $id, 'alias' => 'Home', 'firstname' => 'Jane', 'lastname' => 'Doe', 'company' => '', 'address1' => '1 Rue de la Paix', 'address2' => '', 'postcode' => '75002', 'city' => 'Paris', 'country' => 'France'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function invoice(int $id, int $number): array
    {
        return ['id_order_invoice' => $id, 'number' => $number, 'delivery_number' => 0, 'delivery_date' => null, 'date_add' => '2026-11-01 10:00:00', 'total_paid_tax_excl' => 50, 'total_paid_tax_incl' => 60, 'total_products' => 41.67, 'total_shipping_tax_incl' => 10, 'note' => ''];
    }

    /**
     * @return array<string, mixed>
     */
    private static function history(int $id, int $idState, bool $sendsEmail): array
    {
        return ['id_order_history' => $id, 'id_order_state' => $idState, 'date_add' => '2026-11-0' . $id . ' 10:00:00', 'name' => 'State ' . $idState, 'template' => 'payment', 'send_email' => $sendsEmail ? 1 : 0];
    }
}
