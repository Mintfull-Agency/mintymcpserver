<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\Money;

/**
 * Refunds, returns and cancellations of order products, as the four buttons of the order page
 * ("Partial refund", "Standard refund", "Return products", "Cancel products") do: the same
 * conditions decide which one applies, quantities and amounts are bounded by what is left,
 * and the core handlers create the credit slip, the voucher and put the stock back.
 *
 * Every write starts as a dry run computed by the core refund calculator, so the answer
 * shows exactly what would be refunded before anything is written.
 */
class OrderRefunder
{
    /** Values of PrestaShop\PrestaShop\Core\Domain\Order\VoucherRefundType. */
    public const VOUCHER_REFUND_TYPES = ['product_prices' => 0, 'product_prices_excluding_voucher' => 1];
    public const MAX_LINES = 100;

    public function __construct(
        private readonly OrderLocator $locator,
        private readonly OrderEditRepository $repository,
        private readonly CoreOrderCommands $core,
    ) {
    }

    /**
     * @param list<array{id_order_detail: int, quantity: int, amount: float}> $lines
     *
     * @return array<string, mixed>
     */
    public function refundPartial(
        int $idOrder,
        array $lines,
        float $shippingAmount,
        bool $restock,
        bool $creditSlip,
        bool $voucher,
        ?string $voucherRefundType,
        bool $dryRun,
        int $idShop,
        \Employee $employee,
    ): array {
        self::assertGeneration($creditSlip, $voucher);
        if ([] === $lines && $shippingAmount <= 0) {
            throw new InvalidArgumentsException('Nothing to refund.', 'Pass lines, a shipping_amount, or both.', ['lines' => 'empty']);
        }
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        if (!$facts['paid'] && !$facts['has_payments']) {
            throw new ConflictException('This order has not been paid: there is nothing to refund.', 'Remove products from an unpaid order with order_cancel_products.');
        }

        $checked = $this->checkLines($idOrder, $lines, $facts);
        $shippingLeft = self::refundableShipping($facts, $this->repository->shippingRefunded($idOrder));
        if ($shippingAmount > $shippingLeft + 0.0001) {
            throw new InvalidArgumentsException(
                sprintf('At most %.2f %s of shipping is left to refund.', $shippingLeft, $facts['currency']),
                'Lower shipping_amount.',
                ['shipping_amount' => 'above what is left']
            );
        }
        $type = $this->voucherType($voucherRefundType, $facts, $checked);
        $preview = $this->core->previewRefund($idOrder, self::byDetail($checked, true), $shippingAmount, $type);
        $restocked = !$facts['delivered'] || $restock;

        return $this->finish('partial refund', $idOrder, $facts, $checked, $preview, $restocked, $creditSlip, $voucher, $dryRun, function () use ($idOrder, $checked, $shippingAmount, $restock, $creditSlip, $voucher, $type): void {
            $this->core->issuePartialRefund($idOrder, self::byDetail($checked, true), $shippingAmount, $restock, $creditSlip, $voucher, $type);
        });
    }

    /**
     * @param list<array{id_order_detail: int, quantity: int}> $lines
     *
     * @return array<string, mixed>
     */
    public function refundStandard(
        int $idOrder,
        array $lines,
        bool $refundShipping,
        bool $creditSlip,
        bool $voucher,
        ?string $voucherRefundType,
        bool $dryRun,
        int $idShop,
        \Employee $employee,
    ): array {
        self::assertGeneration($creditSlip, $voucher);
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        $this->assertReturnsEnabled($facts, 'order_refund_partial');
        if (!$facts['paid'] && !$facts['has_payments']) {
            throw new ConflictException('This order has not been paid: there is nothing to refund.', 'Remove products from an unpaid order with order_cancel_products.');
        }
        if ($facts['delivered']) {
            throw new ConflictException('This order has been delivered: a standard refund no longer applies.', 'Use order_return_products (products sent back) or order_refund_partial.');
        }

        $checked = $this->checkLines($idOrder, $lines, $facts);
        $type = $this->voucherType($voucherRefundType, $facts, $checked);
        // As the core: the whole shipping tax included, capped by what earlier credit slips left.
        $shipping = $refundShipping ? (float) $facts['totals']['shipping_tax_incl'] : 0.0;
        $preview = $this->core->previewRefund($idOrder, self::byDetail($checked, false), $shipping, $type);

        return $this->finish('standard refund', $idOrder, $facts, $checked, $preview, true, $creditSlip, $voucher, $dryRun, function () use ($idOrder, $checked, $refundShipping, $creditSlip, $voucher, $type): void {
            $this->core->issueStandardRefund($idOrder, self::quantities($checked), $refundShipping, $creditSlip, $voucher, $type);
        });
    }

    /**
     * @param list<array{id_order_detail: int, quantity: int}> $lines
     *
     * @return array<string, mixed>
     */
    public function returnProducts(
        int $idOrder,
        array $lines,
        bool $restock,
        bool $refundShipping,
        bool $creditSlip,
        bool $voucher,
        ?string $voucherRefundType,
        bool $dryRun,
        int $idShop,
        \Employee $employee,
    ): array {
        self::assertGeneration($creditSlip, $voucher);
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        $this->assertReturnsEnabled($facts, 'order_refund_partial');
        if (!$facts['delivered']) {
            throw new ConflictException('This order has not been delivered yet: products cannot be returned.', 'Use order_refund_standard (paid order) or order_cancel_products (unpaid order).');
        }

        $checked = $this->checkLines($idOrder, $lines, $facts);
        $type = $this->voucherType($voucherRefundType, $facts, $checked);
        $shipping = $refundShipping ? (float) $facts['totals']['shipping_tax_incl'] : 0.0;
        $preview = $this->core->previewRefund($idOrder, self::byDetail($checked, false), $shipping, $type);

        return $this->finish('return', $idOrder, $facts, $checked, $preview, $restock, $creditSlip, $voucher, $dryRun, function () use ($idOrder, $checked, $restock, $refundShipping, $creditSlip, $voucher, $type): void {
            $this->core->issueReturn($idOrder, self::quantities($checked), $restock, $refundShipping, $creditSlip, $voucher, $type);
        });
    }

    /**
     * @param list<array{id_order_detail: int, quantity: int}> $lines
     *
     * @return array<string, mixed>
     */
    public function cancelProducts(int $idOrder, array $lines, bool $dryRun, int $idShop, \Employee $employee): array
    {
        $facts = $this->locator->forWrite($idOrder, $idShop, $employee);
        $this->assertReturnsEnabled($facts, 'order_cancel');
        if ($facts['delivered']) {
            throw new ConflictException('This order has been delivered: its products cannot be cancelled.', 'Use order_return_products.');
        }
        if ($facts['paid'] || $facts['has_payments']) {
            throw new ConflictException('This order has been paid: cancelling products would not refund the customer.', 'Use order_refund_standard or order_refund_partial.');
        }

        $checked = $this->checkLines($idOrder, $lines, $facts);
        $left = 0;
        foreach ($this->repository->lines($idOrder) as $line) {
            $left += (int) $line['product_quantity'] - ($checked[(int) $line['id_order_detail']]['quantity'] ?? 0);
        }
        $summary = array_values(array_map(static fn (array $line): array => [
            'id_order_detail' => $line['id_order_detail'],
            'name' => $line['name'],
            'quantity_cancelled' => $line['quantity'],
            'quantity_left' => $line['ordered'] - $line['quantity'],
        ], $checked));

        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_order' => $idOrder,
                'would_cancel' => $summary,
                'order_would_be_cancelled' => $left <= 0,
                'note' => 'The quantities would leave the order, its totals would be recomputed and the stock put back'
                    . ($left <= 0 ? '; no product would be left, so the order would get the status Canceled and the customer an email' : '')
                    . '. Call again with the same arguments, dry_run=false and the confirmation_token of this answer once the user has confirmed.',
            ];
        }

        $this->core->cancelProducts($idOrder, self::quantities($checked));
        $after = $this->locator->inspector()->facts($idOrder) ?? $facts;

        return [
            'cancelled' => true,
            'id_order' => $idOrder,
            'lines' => $summary,
            'order_cancelled' => (int) $after['current_state'] === (int) \Configuration::get('PS_OS_CANCELED'),
            'status' => ['id_order_state' => $after['current_state'], 'name' => $after['state_name']],
            'previous_totals' => $facts['totals'],
            'totals' => $after['totals'],
            'currency' => $facts['currency'],
        ];
    }

    /**
     * Shipping a partial refund may still give back, in the refund tax mode, capped as the core
     * caps it (the order shipping minus the shipping of earlier credit slips, tax included).
     *
     * @param array<string, mixed> $facts
     */
    public static function refundableShipping(array $facts, float $alreadyRefunded): float
    {
        $shipping = $facts['refund_tax_included'] ? $facts['totals']['shipping_tax_incl'] : $facts['totals']['shipping_tax_excl'];

        return max(0.0, Money::round($shipping - $alreadyRefunded));
    }

    /**
     * @param array<string, mixed> $facts
     * @param array<int, array<string, mixed>> $checked
     * @param array{lines: array<int, array{quantity: int, amount_tax_excl: float, amount_tax_incl: float}>, shipping: float, total: float, tax_included: bool} $preview
     * @param \Closure(): void $issue
     *
     * @return array<string, mixed>
     */
    private function finish(string $kind, int $idOrder, array $facts, array $checked, array $preview, bool $restocked, bool $creditSlip, bool $voucher, bool $dryRun, \Closure $issue): array
    {
        $lines = [];
        foreach ($preview['lines'] as $idOrderDetail => $refund) {
            $lines[] = [
                'id_order_detail' => $idOrderDetail,
                'name' => $checked[$idOrderDetail]['name'] ?? '',
                'quantity' => $refund['quantity'],
                'amount_tax_excl' => $refund['amount_tax_excl'],
                'amount_tax_incl' => $refund['amount_tax_incl'],
            ];
        }
        $answer = [
            'id_order' => $idOrder,
            'lines' => $lines,
            'shipping_refunded' => $preview['shipping'],
            'total_refunded' => $preview['total'],
            'amounts_tax_included' => $preview['tax_included'],
            'currency' => $facts['currency'],
            'restocked' => $restocked,
            'credit_slip' => $creditSlip,
            'voucher' => $voucher,
        ];

        if ($dryRun) {
            return ['dry_run' => true] + $answer + [
                'note' => sprintf('Nothing was written. This %s would be recorded as shown. Show it to the user and call again with the same arguments, dry_run=false and the confirmation_token of this answer once they confirm: it cannot be undone.', $kind),
            ];
        }

        $slipBefore = $this->repository->lastCreditSlipId($idOrder);
        $ruleBefore = $this->repository->lastCartRuleIdOfCustomer((int) $facts['id_customer']);
        $issue();
        $slipAfter = $this->repository->lastCreditSlipId($idOrder);
        $ruleAfter = $this->repository->lastCartRuleIdOfCustomer((int) $facts['id_customer']);

        $answer['refunded'] = true;
        $answer['credit_slip'] = $creditSlip && $slipAfter > $slipBefore ? ['id_order_slip' => $slipAfter] : null;
        $answer['voucher'] = null;
        if ($voucher && $ruleAfter > $ruleBefore) {
            $rule = $this->repository->cartRuleCode($ruleAfter);
            $answer['voucher'] = ['id_cart_rule' => $ruleAfter, 'code' => (string) ($rule['code'] ?? '')];
        }
        if (($creditSlip && null === $answer['credit_slip']) || ($voucher && null === $answer['voucher'] && $preview['total'] > 0)) {
            $answer['warning'] = 'The refund was recorded, but its credit slip or voucher could not be found afterwards: check the order in the back office.';
        }

        return ['refunded' => true] + $answer;
    }

    /**
     * @param list<array<string, int|float>> $lines
     * @param array<string, mixed> $facts
     *
     * @return array<int, array{id_order_detail: int, name: string, quantity: int, amount: float|null, ordered: int, refunded: float}>
     */
    private function checkLines(int $idOrder, array $lines, array $facts): array
    {
        if (count($lines) > self::MAX_LINES) {
            throw new InvalidArgumentsException(sprintf('At most %d lines per call.', self::MAX_LINES), 'Split the refund.', ['lines' => 'too many']);
        }

        $orderLines = [];
        foreach ($this->repository->lines($idOrder) as $line) {
            $orderLines[(int) $line['id_order_detail']] = $line;
        }

        $problems = [];
        $checked = [];
        foreach ($lines as $index => $line) {
            $id = (int) $line['id_order_detail'];
            $path = sprintf('lines[%d]', $index);
            if (!isset($orderLines[$id])) {
                $problems[$path] = sprintf('#%d is not a line of this order', $id);
                continue;
            }
            if (isset($checked[$id])) {
                $problems[$path] = sprintf('line #%d is given twice', $id);
                continue;
            }
            $row = $orderLines[$id];
            $left = (int) $row['product_quantity'] - (int) $row['product_quantity_refunded'] - (int) $row['product_quantity_return'];
            $quantity = (int) $line['quantity'];
            if ($quantity > $left) {
                $problems[$path] = sprintf('quantity %d is above what is left on line #%d (%d)', $quantity, $id, $left);
                continue;
            }

            $unit = (float) ($facts['refund_tax_included'] ? $row['unit_price_tax_incl'] : $row['unit_price_tax_excl']);
            $amount = null;
            if (array_key_exists('amount', $line)) {
                $amount = (float) $line['amount'];
                $max = round($quantity * $unit, 2);
                if ($amount > $max + 0.0001) {
                    $problems[$path] = sprintf('amount %.2f is above %d x the unit price (%.2f %s)', $amount, $quantity, $max, $facts['refund_tax_included'] ? 'tax incl.' : 'tax excl.');
                    continue;
                }
            }

            $checked[$id] = [
                'id_order_detail' => $id,
                'name' => (string) $row['product_name'],
                'quantity' => $quantity,
                'amount' => $amount,
                'ordered' => (int) $row['product_quantity'],
                // What the core refunds for this line: the amount given, or quantity x unit price.
                'refunded' => $amount ?? $quantity * $unit,
            ];
        }

        if ([] !== $problems) {
            $text = implode('; ', array_map(static fn (string $path, string $problem): string => $path . ': ' . $problem, array_keys($problems), $problems));
            throw new InvalidArgumentsException('Nothing was written. ' . $text . '.', 'Read the refundable quantities and unit prices with order_edit_options, then call again.', $problems);
        }
        if ([] === $checked && [] !== $lines) {
            throw new InvalidArgumentsException('No line to process.', 'Pass at least one line.', ['lines' => 'empty']);
        }

        return $checked;
    }

    /**
     * @param array<string, mixed> $facts
     */
    private function assertReturnsEnabled(array $facts, string $alternative): void
    {
        if (1 !== (int) \Configuration::get('PS_ORDER_RETURN', null, null, (int) $facts['id_shop'])) {
            throw new ConflictException(
                'Merchandise returns are disabled on this shop, so the back office does not offer this action.',
                sprintf('Enable them in Customer Service > Merchandise Returns, or use %s.', $alternative)
            );
        }
    }

    /**
     * As the order page: the initial voucher is deducted by default, but never when it is larger
     * than the products refunded (the page then disables that choice). The core would accept it
     * and record a negative refund: products marked refunded, no credit slip, no voucher.
     *
     * @param array<string, mixed> $facts
     * @param array<int, array{refunded: float}> $checked
     */
    private function voucherType(?string $voucherRefundType, array $facts, array $checked): int
    {
        $discounts = (float) $facts['total_discounts'];
        $products = array_sum(array_map(static fn (array $line): float => (float) $line['refunded'], $checked));
        $voucherFits = $products - $discounts >= 0;
        if (null === $voucherRefundType) {
            return $discounts > 0 && $voucherFits ? self::VOUCHER_REFUND_TYPES['product_prices_excluding_voucher'] : self::VOUCHER_REFUND_TYPES['product_prices'];
        }
        if ($discounts <= 0) {
            throw new InvalidArgumentsException('voucher_refund_type only applies to an order paid partly with a voucher.', 'Leave it out.', ['voucher_refund_type' => 'order without voucher']);
        }
        $type = self::VOUCHER_REFUND_TYPES[$voucherRefundType];
        if (self::VOUCHER_REFUND_TYPES['product_prices_excluding_voucher'] === $type && !$voucherFits) {
            throw new InvalidArgumentsException(
                sprintf('The initial voucher (%.2f %s) is larger than the products refunded (%.2f): the refund would be negative.', $discounts, $facts['currency'], $products),
                'Use voucher_refund_type=product_prices (or leave it out), as the order page does in that case.',
                ['voucher_refund_type' => 'voucher larger than the refund']
            );
        }

        return $type;
    }

    private static function assertGeneration(bool $creditSlip, bool $voucher): void
    {
        if (!$creditSlip && !$voucher) {
            throw new InvalidArgumentsException('A refund needs a credit slip, a voucher, or both.', 'Set credit_slip or voucher to true.', ['credit_slip' => 'credit_slip or voucher must be true']);
        }
    }

    /**
     * @param array<int, array{quantity: int, amount: float|null}> $checked
     *
     * @return array<int, array{quantity: int, amount: float|null}>
     */
    private static function byDetail(array $checked, bool $withAmount): array
    {
        return array_map(static fn (array $line): array => ['quantity' => $line['quantity'], 'amount' => $withAmount ? $line['amount'] : null], $checked);
    }

    /**
     * @param array<int, array{quantity: int}> $checked
     *
     * @return array<int, int>
     */
    private static function quantities(array $checked): array
    {
        return array_map(static fn (array $line): int => $line['quantity'], $checked);
    }
}
