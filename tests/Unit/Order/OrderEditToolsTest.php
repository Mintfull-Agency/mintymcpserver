<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Order\OrderDetailsReader;
use Mintfull\MintyMcpServer\Order\OrderEditor;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\OrderEditTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class OrderEditToolsTest extends OrderTestCase
{
    private OrderDetailsReader&MockObject $reader;
    private OrderEditor&MockObject $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = $this->createMock(OrderDetailsReader::class);
        $this->editor = $this->createMock(OrderEditor::class);
    }

    /**
     * @param array{Capability, bool, bool, bool, bool} $expected capability, readOnly, destructive, idempotent, logArguments
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(string $name, array $expected): void
    {
        $tool = self::tool($this->tools(), $name);

        self::assertSame($expected, [$tool->capability, $tool->readOnly, $tool->destructive, $tool->idempotent, $tool->logArguments]);
    }

    /**
     * @return array<string, array{string, array{Capability, bool, bool, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        return [
            'order_edit_options' => ['order_edit_options', [Capability::ORDERS_READ, true, false, true, true]],
            'order_documents_list' => ['order_documents_list', [Capability::ORDERS_READ, true, false, true, true]],
            'order_set_carrier' => ['order_set_carrier', [Capability::ORDERS_UPDATE, false, true, true, true]],
            'order_set_address' => ['order_set_address', [Capability::ORDERS_UPDATE, false, true, true, true]],
            'order_add_payment' => ['order_add_payment', [Capability::ORDERS_UPDATE, false, false, false, false]],
            'order_add_discount' => ['order_add_discount', [Capability::ORDERS_UPDATE, false, false, false, true]],
            'order_delete_discount' => ['order_delete_discount', [Capability::ORDERS_UPDATE, false, true, false, true]],
            'order_generate_invoice' => ['order_generate_invoice', [Capability::ORDERS_UPDATE, false, false, false, true]],
            'order_set_invoice_note' => ['order_set_invoice_note', [Capability::ORDERS_UPDATE, false, false, true, false]],
            'order_resend_status_email' => ['order_resend_status_email', [Capability::ORDERS_UPDATE, false, false, false, true]],
        ];
    }

    public function testGetTools_NamesAndArguments_AreSnakeCase(): void
    {
        self::assertSnakeCaseArguments($this->tools()->getTools());
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function confirmedWrites(): iterable
    {
        yield 'order_add_payment' => ['order_add_payment', 'addPayment', ['id_order' => 7, 'amount' => 10, 'payment_method' => 'Bank transfer']];
        yield 'order_add_discount' => ['order_add_discount', 'addDiscount', ['id_order' => 7, 'name' => 'Gesture', 'type' => 'percent', 'value' => 10]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('confirmedWrites')]
    public function testHandler_DryRunDefaultOrFalse_ReachesTheEditor(string $name, string $method, array $arguments): void
    {
        $passed = [];
        $this->editor->expects(self::exactly(2))->method($method)->willReturnCallback(static function (mixed ...$args) use (&$passed): array {
            $passed[] = end($args);

            return [];
        });
        $tool = self::tool($this->tools(), $name);

        ($tool->handler)(new Args($arguments), self::context());
        ($tool->handler)(new Args($arguments + ['dry_run' => false]), self::context());

        self::assertSame([true, false], $passed, 'Without dry_run nothing is written.');
        self::assertArrayHasKey('dry_run', $tool->properties);
        self::assertStringContainsString('dry_run=false', $tool->description);
    }

    public function testAddPayment_MissingAmount_IsRefused(): void
    {
        $this->editor->expects(self::never())->method('addPayment');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('"amount" is required');

        (self::tool($this->tools(), 'order_add_payment')->handler)(new Args(['id_order' => 7, 'payment_method' => 'Bank transfer']), self::context());
    }

    public function testSetAddress_UnknownType_IsRefused(): void
    {
        $this->editor->expects(self::never())->method('setAddress');

        $this->expectException(InvalidArgumentsException::class);

        (self::tool($this->tools(), 'order_set_address')->handler)(new Args(['id_order' => 7, 'address_type' => 'billing', 'id_address' => 3]), self::context());
    }

    public function testEditOptions_PersonalDataRight_IsPassedOn(): void
    {
        $this->reader->expects(self::once())->method('editOptions')->with(7, 1, 1, false)->willReturn([]);

        (self::tool($this->tools(), 'order_edit_options')->handler)(new Args(['id_order' => 7]), self::context([Capability::PERSONAL_DATA_READ]));
    }

    public function testDocumentsList_WithoutPersonalDataRight_AsksForMaskedDocuments(): void
    {
        $this->reader->expects(self::once())->method('documents')->with(7, 1, 1, false)->willReturn([]);

        (self::tool($this->tools(), 'order_documents_list')->handler)(new Args(['id_order' => 7]), self::context([Capability::PERSONAL_DATA_READ]));
    }

    public function testDocumentsList_WithPersonalDataRight_AsksForFullDocuments(): void
    {
        $this->reader->expects(self::once())->method('documents')->with(7, 1, 1, true)->willReturn([]);

        (self::tool($this->tools(), 'order_documents_list')->handler)(new Args(['id_order' => 7]), self::context());
    }

    private function tools(): OrderEditTools
    {
        return new OrderEditTools($this->reader, $this->editor);
    }
}
