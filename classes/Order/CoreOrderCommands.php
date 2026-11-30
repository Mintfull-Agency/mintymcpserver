<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PrestaShop\Decimal\DecimalNumber;
use PrestaShop\PrestaShop\Adapter\Configuration as AdapterConfiguration;
use PrestaShop\PrestaShop\Adapter\ContextStateManager;
use PrestaShop\PrestaShop\Adapter\LegacyContext;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\AddCartRuleToOrderHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\AddPaymentHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\AddProductToOrderHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\CancelOrderProductHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\ChangeOrderDeliveryAddressHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\ChangeOrderInvoiceAddressHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\DeleteCartRuleFromOrderHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\DeleteProductFromOrderHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\GenerateInvoiceHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\IssuePartialRefundHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\IssueReturnProductHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\IssueStandardRefundHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\ResendOrderEmailHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\UpdateInvoiceNoteHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\UpdateOrderShippingDetailsHandler;
use PrestaShop\PrestaShop\Adapter\Order\CommandHandler\UpdateProductInOrderHandler;
use PrestaShop\PrestaShop\Adapter\Order\OrderAmountUpdater;
use PrestaShop\PrestaShop\Adapter\Order\OrderDetailUpdater;
use PrestaShop\PrestaShop\Adapter\Order\OrderProductQuantityUpdater;
use PrestaShop\PrestaShop\Adapter\Order\Refund\OrderProductRemover;
use PrestaShop\PrestaShop\Adapter\Order\Refund\OrderRefundCalculator;
use PrestaShop\PrestaShop\Adapter\Order\Refund\OrderRefundUpdater;
use PrestaShop\PrestaShop\Adapter\Order\Refund\OrderSlipCreator;
use PrestaShop\PrestaShop\Adapter\Order\Refund\VoucherGenerator;
use PrestaShop\PrestaShop\Core\Domain\Exception\DomainException;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\AddCartRuleToOrderCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\CancelOrderProductCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\ChangeOrderDeliveryAddressCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\ChangeOrderInvoiceAddressCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\DeleteCartRuleFromOrderCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\IssuePartialRefundCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\IssueReturnProductCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\IssueStandardRefundCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\ResendOrderEmailCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Command\UpdateOrderShippingDetailsCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Invoice\Command\GenerateInvoiceCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Invoice\Command\UpdateInvoiceNoteCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Payment\Command\AddPaymentCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Product\Command\AddProductToOrderCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Product\Command\DeleteProductFromOrderCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\Product\Command\UpdateProductInOrderCommand;
use PrestaShop\PrestaShop\Core\Domain\Order\ValueObject\OrderDetailRefund;
use PrestaShop\PrestaShop\Core\Localization\Locale;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Runs the PrestaShop 9 back-office order command handlers from the MCP endpoint.
 *
 * The endpoint is a front controller: the back-office Symfony container (where these handlers
 * are services) is not available. The handlers and their collaborators are plain classes whose
 * constructors only take other plain classes, unchanged from 9.0 to 9.3, so they are built here
 * with "new" and run exactly as the order page runs them (same objects, hooks, emails, stock).
 *
 * The order line handlers are the exception: from 9.2 they also take the shipment services
 * (Doctrine repositories) that only the back office can build. They are built by reflection
 * from what is available, and order line editing is unavailable when that is not enough.
 */
class CoreOrderCommands
{
    private ?bool $linesEditable = null;

    public function __construct(private readonly ModuleLogger $logger)
    {
    }

    public function changeCarrier(int $idOrder, int $idOrderCarrier, int $idCarrier, string $currentTrackingNumber): void
    {
        $context = $this->contextStateManager();
        // The current tracking number is given back unchanged: no "in transit" email is sent.
        $this->run(fn () => (new UpdateOrderShippingDetailsHandler($this->amountUpdater($context), $context))
            ->handle(new UpdateOrderShippingDetailsCommand($idOrder, $idOrderCarrier, $idCarrier, $currentTrackingNumber)));
    }

    public function changeDeliveryAddress(int $idOrder, int $idAddress): void
    {
        $context = $this->contextStateManager();
        $amounts = $this->amountUpdater($context);
        $this->run(fn () => (new ChangeOrderDeliveryAddressHandler($amounts, $this->detailUpdater($context), $context, $this->quantityUpdater($context, $amounts)))
            ->handle(new ChangeOrderDeliveryAddressCommand($idOrder, $idAddress)));
    }

    public function changeInvoiceAddress(int $idOrder, int $idAddress): void
    {
        $context = $this->contextStateManager();
        $this->run(fn () => (new ChangeOrderInvoiceAddressHandler($this->amountUpdater($context), $this->detailUpdater($context)))
            ->handle(new ChangeOrderInvoiceAddressCommand($idOrder, $idAddress)));
    }

    public function addPayment(
        int $idOrder,
        string $date,
        string $method,
        string $amount,
        int $idCurrency,
        int $idEmployee,
        ?int $idOrderInvoice,
        ?string $transactionId,
    ): void {
        $this->run(fn () => (new AddPaymentHandler())->handle(
            new AddPaymentCommand($idOrder, $date, $method, $amount, $idCurrency, $idEmployee, $idOrderInvoice, $transactionId)
        ));
    }

    /**
     * @param 'percent'|'amount'|'free_shipping' $type
     */
    public function addDiscount(int $idOrder, string $name, string $type, ?string $value, ?int $idOrderInvoice): void
    {
        $context = $this->contextStateManager();
        $this->run(fn () => (new AddCartRuleToOrderHandler($this->amountUpdater($context), $context))
            ->handle(new AddCartRuleToOrderCommand($idOrder, $name, $type, $value, $idOrderInvoice)));
    }

    public function deleteDiscount(int $idOrder, int $idOrderCartRule): void
    {
        $context = $this->contextStateManager();
        $amounts = $this->amountUpdater($context);
        $this->run(fn () => (new DeleteCartRuleFromOrderHandler($amounts, $this->quantityUpdater($context, $amounts), $context))
            ->handle(new DeleteCartRuleFromOrderCommand($idOrder, $idOrderCartRule)));
    }

    public function generateInvoice(int $idOrder): void
    {
        $this->run(fn () => (new GenerateInvoiceHandler())->handle(new GenerateInvoiceCommand($idOrder)));
    }

    public function setInvoiceNote(int $idOrderInvoice, string $note): void
    {
        $this->run(fn () => (new UpdateInvoiceNoteHandler())->handle(new UpdateInvoiceNoteCommand($idOrderInvoice, $note)));
    }

    public function resendStatusEmail(int $idOrder, int $idOrderState, int $idOrderHistory): void
    {
        $this->run(fn () => (new ResendOrderEmailHandler())->handle(new ResendOrderEmailCommand($idOrder, $idOrderState, $idOrderHistory)));
    }

    /**
     * Computes a refund exactly as the core will, without writing anything.
     *
     * @param array<int, array{quantity: int, amount: float|null}> $lines by id_order_detail
     *
     * @return array{lines: array<int, array{quantity: int, amount_tax_excl: float, amount_tax_incl: float}>, shipping: float, total: float, tax_included: bool}
     */
    public function previewRefund(int $idOrder, array $lines, float $shipping, int $voucherRefundType): array
    {
        $refunds = [];
        foreach ($lines as $idOrderDetail => $line) {
            $refunds[] = null === $line['amount']
                ? OrderDetailRefund::createStandardRefund($idOrderDetail, $line['quantity'])
                : OrderDetailRefund::createPartialRefund($idOrderDetail, $line['quantity'], self::decimal((float) $line['amount']));
        }

        $summary = $this->run(fn () => (new OrderRefundCalculator())->computeOrderRefund(
            new \Order($idOrder),
            $refunds,
            new DecimalNumber(self::decimal($shipping)),
            $voucherRefundType,
            null
        ));

        $result = [];
        foreach ($summary->getProductRefunds() as $idOrderDetail => $refund) {
            $result[(int) $idOrderDetail] = [
                'quantity' => (int) $refund['quantity'],
                'amount_tax_excl' => round((float) $refund['total_refunded_tax_excl'], 2),
                'amount_tax_incl' => round((float) $refund['total_refunded_tax_incl'], 2),
            ];
        }

        return [
            'lines' => $result,
            'shipping' => round($summary->getRefundedShipping(), 2),
            'total' => round($summary->getRefundedAmount(), 2),
            'tax_included' => $summary->isTaxIncluded(),
        ];
    }

    /**
     * @param array<int, array{quantity: int, amount: float|null}> $lines by id_order_detail
     */
    public function issuePartialRefund(int $idOrder, array $lines, float $shipping, bool $restock, bool $creditSlip, bool $voucher, int $voucherRefundType): void
    {
        $refunds = array_map(static fn (array $line): array => ['quantity' => $line['quantity'], 'amount' => self::decimal((float) $line['amount'])], $lines);
        $context = $this->contextStateManager();
        $this->run(fn () => (new IssuePartialRefundHandler(...$this->refundServices($context)))->handle(
            new IssuePartialRefundCommand($idOrder, $refunds, self::decimal($shipping), $restock, $creditSlip, $voucher, $voucherRefundType)
        ));
    }

    /**
     * @param array<int, int> $quantities by id_order_detail
     */
    public function issueStandardRefund(int $idOrder, array $quantities, bool $refundShipping, bool $creditSlip, bool $voucher, int $voucherRefundType): void
    {
        $context = $this->contextStateManager();
        $this->run(fn () => (new IssueStandardRefundHandler(...$this->refundServices($context)))->handle(
            new IssueStandardRefundCommand($idOrder, self::quantityRows($quantities), $refundShipping, $creditSlip, $voucher, $voucherRefundType)
        ));
    }

    /**
     * @param array<int, int> $quantities by id_order_detail
     */
    public function issueReturn(int $idOrder, array $quantities, bool $restock, bool $refundShipping, bool $creditSlip, bool $voucher, int $voucherRefundType): void
    {
        $context = $this->contextStateManager();
        $this->run(fn () => (new IssueReturnProductHandler(...$this->refundServices($context)))->handle(
            new IssueReturnProductCommand($idOrder, self::quantityRows($quantities), $restock, $refundShipping, $creditSlip, $voucher, $voucherRefundType)
        ));
    }

    /**
     * @param array<int, int> $quantities by id_order_detail
     */
    public function cancelProducts(int $idOrder, array $quantities): void
    {
        $context = $this->contextStateManager();
        $amounts = $this->amountUpdater($context);
        $this->run(fn () => (new CancelOrderProductHandler($this->quantityUpdater($context, $amounts), new PsrLoggerBridge($this->logger), $this->translator()))
            ->handle(new CancelOrderProductCommand($quantities, $idOrder)));
    }

    /**
     * Whether this PrestaShop version lets order lines be edited outside the back office.
     *
     * Called while the tools are listed: it never throws, a handler class the core does not
     * have (or cannot load) simply means "no".
     */
    public function canEditLines(): bool
    {
        if (null !== $this->linesEditable) {
            return $this->linesEditable;
        }

        try {
            foreach ([AddProductToOrderHandler::class, UpdateProductInOrderHandler::class, DeleteProductFromOrderHandler::class] as $class) {
                if (!class_exists($class) || null === $this->lineHandlerArguments($class, null)) {
                    return $this->linesEditable = false;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->info('Order line editing is unavailable: ' . $e->getMessage(), ['exception' => $e::class]);

            return $this->linesEditable = false;
        }

        return $this->linesEditable = true;
    }

    public function addProduct(
        int $idOrder,
        int $idProduct,
        int $idProductAttribute,
        float $priceTaxIncl,
        float $priceTaxExcl,
        int $quantity,
        ?int $idOrderInvoice,
        bool $freeShipping,
    ): void {
        $command = null === $idOrderInvoice
            ? AddProductToOrderCommand::withNewInvoice($idOrder, $idProduct, $idProductAttribute, self::decimal($priceTaxIncl), self::decimal($priceTaxExcl), $quantity, $freeShipping)
            : AddProductToOrderCommand::toExistingInvoice($idOrder, $idOrderInvoice, $idProduct, $idProductAttribute, self::decimal($priceTaxIncl), self::decimal($priceTaxExcl), $quantity);
        $handler = $this->lineHandler(AddProductToOrderHandler::class);
        $this->run(fn () => $handler->handle($command));
    }

    public function updateProduct(int $idOrder, int $idOrderDetail, float $priceTaxIncl, float $priceTaxExcl, int $quantity, ?int $idOrderInvoice): void
    {
        $handler = $this->lineHandler(UpdateProductInOrderHandler::class);
        $this->run(fn () => $handler->handle(
            new UpdateProductInOrderCommand($idOrder, $idOrderDetail, self::decimal($priceTaxIncl), self::decimal($priceTaxExcl), $quantity, $idOrderInvoice)
        ));
    }

    public function deleteProduct(int $idOrder, int $idOrderDetail): void
    {
        $handler = $this->lineHandler(DeleteProductFromOrderHandler::class);
        $this->run(fn () => $handler->handle(new DeleteProductFromOrderCommand($idOrder, $idOrderDetail)));
    }

    /**
     * Runs a core call and turns the refusals of the order domain into an answer the client can act on.
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private function run(callable $call): mixed
    {
        try {
            return $call();
        } catch (DomainException $e) {
            $reason = '' !== trim($e->getMessage()) ? $e->getMessage() : (new \ReflectionClass($e))->getShortName();
            $this->logger->info('PrestaShop refused an order change: ' . $reason, ['exception' => $e::class, 'code' => (int) $e->getCode()]);

            throw new ConflictException(
                sprintf('PrestaShop refused the change: %s.', rtrim($reason, '.')),
                'Read the order again (order_edit_options) before retrying: the back office would refuse it the same way.'
            );
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function lineHandler(string $class): object
    {
        $context = $this->contextStateManager();
        $arguments = $this->lineHandlerArguments($class, $context);
        if (null === $arguments) {
            throw new ToolException(
                'This PrestaShop version edits order lines together with their shipments, which only the back office can do.',
                'Change the products of this order in the back office (Orders > order > Products).'
            );
        }

        return (new \ReflectionClass($class))->newInstanceArgs($arguments);
    }

    /**
     * Arguments for a line handler built from the services available here, or null when it
     * needs one that only the back office container can provide.
     *
     * @param class-string $class
     *
     * @return list<mixed>|null
     */
    private function lineHandlerArguments(string $class, ?ContextStateManager $context): ?array
    {
        $constructor = (new \ReflectionClass($class))->getConstructor();
        if (null === $constructor) {
            return [];
        }

        $available = [TranslatorInterface::class, ContextStateManager::class, OrderAmountUpdater::class, OrderProductQuantityUpdater::class, OrderDetailUpdater::class];
        $amounts = null === $context ? null : $this->amountUpdater($context);
        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (!$type instanceof \ReflectionNamedType || !in_array($type->getName(), $available, true)) {
                return null;
            }
            if (null !== $context && null !== $amounts) {
                $arguments[] = match ($type->getName()) {
                    TranslatorInterface::class => $this->translator(),
                    ContextStateManager::class => $context,
                    OrderAmountUpdater::class => $amounts,
                    OrderProductQuantityUpdater::class => $this->quantityUpdater($context, $amounts),
                    default => $this->detailUpdater($context),
                };
            }
        }

        return $arguments;
    }

    /**
     * @return array{AdapterConfiguration, OrderRefundCalculator, OrderSlipCreator, VoucherGenerator, OrderRefundUpdater, ContextStateManager}
     */
    private function refundServices(ContextStateManager $context): array
    {
        $configuration = new AdapterConfiguration();
        $translator = $this->translator();
        $locale = \Context::getContext()->getCurrentLocale();
        if (!$locale instanceof Locale) {
            throw new ToolException('The shop locale is not loaded, so the refund cannot be computed.', 'Retry in a moment; if it persists, refund from the back office.');
        }

        return [
            $configuration,
            new OrderRefundCalculator(),
            new OrderSlipCreator($configuration, $translator),
            new VoucherGenerator($locale, $translator),
            new OrderRefundUpdater(),
            $context,
        ];
    }

    private function contextStateManager(): ContextStateManager
    {
        return new ContextStateManager(new LegacyContext());
    }

    private function amountUpdater(ContextStateManager $context): OrderAmountUpdater
    {
        return new OrderAmountUpdater(new AdapterConfiguration(), $context, $this->detailUpdater($context), new OrderProductRemover());
    }

    private function detailUpdater(ContextStateManager $context): OrderDetailUpdater
    {
        return new OrderDetailUpdater($context, new AdapterConfiguration());
    }

    private function quantityUpdater(ContextStateManager $context, OrderAmountUpdater $amounts): OrderProductQuantityUpdater
    {
        return new OrderProductQuantityUpdater($amounts, new OrderProductRemover(), $context);
    }

    private function translator(): TranslatorInterface
    {
        return \Context::getContext()->getTranslator();
    }

    /**
     * @param array<int, int> $quantities
     *
     * @return array<int, array{quantity: int}>
     */
    private static function quantityRows(array $quantities): array
    {
        return array_map(static fn (int $quantity): array => ['quantity' => $quantity], $quantities);
    }

    private static function decimal(float $value): string
    {
        return number_format($value, 6, '.', '');
    }
}
