<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

/**
 * The PDF documents of an order, rendered by PrestaShop exactly as the back office "View invoice",
 * "View delivery slip" and credit slip buttons do, in the language of the order.
 */
class OrderPdfRenderer
{
    public const INVOICE = 'invoice';
    public const DELIVERY_SLIP = 'delivery_slip';
    public const CREDIT_SLIP = 'credit_slip';
    public const TYPES = [self::INVOICE, self::DELIVERY_SLIP, self::CREDIT_SLIP];

    /**
     * @return array{files: list<array{name: string, contents: string}>, missing: ?string} missing: why the
     *                                                                                     document does not exist yet
     */
    public function render(int $idOrder, string $type): array
    {
        $order = new \Order($idOrder);
        $context = \Context::getContext();
        $previousLanguage = $context->language;
        $language = new \Language((int) $order->id_lang);
        if (\Validate::isLoadedObject($language)) {
            // A deleted language falls back to the one of the context.
            $context->language = $language;
        }

        try {
            return match ($type) {
                self::INVOICE => $this->invoice($order),
                self::DELIVERY_SLIP => $this->deliverySlip($order),
                self::CREDIT_SLIP => $this->creditSlips($order),
                default => throw new \InvalidArgumentException('Unknown document type ' . $type . '.'),
            };
        } finally {
            $context->language = $previousLanguage;
        }
    }

    /**
     * @return array{files: list<array{name: string, contents: string}>, missing: ?string}
     */
    private function invoice(\Order $order): array
    {
        if (!$order->hasInvoice()) {
            return ['files' => [], 'missing' => 'The order has no invoice yet: order_generate_invoice creates it, or the status that creates invoices.'];
        }
        $invoices = $order->getInvoicesCollection();
        $first = $invoices->getFirst();
        $number = $first instanceof \OrderInvoice
            ? $first->getInvoiceNumberFormatted((int) $order->id_lang, (int) $order->id_shop)
            : (string) $order->invoice_number;

        return ['files' => [[
            'name' => self::fileName('invoice', ltrim($number, '#')),
            'contents' => $this->pdf($invoices, \PDF::TEMPLATE_INVOICE),
        ]], 'missing' => null];
    }

    /**
     * @return array{files: list<array{name: string, contents: string}>, missing: ?string}
     */
    private function deliverySlip(\Order $order): array
    {
        if ((int) $order->delivery_number <= 0) {
            return ['files' => [], 'missing' => 'The order has no delivery slip yet: PrestaShop creates it with the status that ships the order.'];
        }
        $prefix = (string) \Configuration::get('PS_DELIVERY_PREFIX', (int) $order->id_lang, null, (int) $order->id_shop);

        return ['files' => [[
            'name' => self::fileName('delivery-slip', $prefix . sprintf('%06d', (int) $order->delivery_number)),
            'contents' => $this->pdf($order->getInvoicesCollection(), \PDF::TEMPLATE_DELIVERY_SLIP),
        ]], 'missing' => null];
    }

    /**
     * An order without credit slip is the normal case: nothing is reported missing.
     *
     * @return array{files: list<array{name: string, contents: string}>, missing: ?string}
     */
    private function creditSlips(\Order $order): array
    {
        $prefix = (string) \Configuration::get('PS_CREDIT_SLIP_PREFIX', (int) $order->id_lang, null, (int) $order->id_shop);
        $files = [];
        foreach ($order->getOrderSlipsCollection()->getResults() as $slip) {
            $files[] = [
                'name' => self::fileName('credit-slip', $prefix . sprintf('%06d', (int) $slip->id)),
                'contents' => $this->pdf($slip, \PDF::TEMPLATE_ORDER_SLIP),
            ];
        }

        return ['files' => $files, 'missing' => null];
    }

    /**
     * A slash in a number or a prefix (year in the invoice number: "2026/000123") would make a sub-folder in the archive.
     */
    private static function fileName(string $document, string $number): string
    {
        return $document . '-' . strtr($number, ['/' => '-', '\\' => '-']) . '.pdf';
    }

    private function pdf(mixed $objects, string $template): string
    {
        $contents = (new \PDF($objects, $template, \Context::getContext()->smarty))->render(false);
        if (!is_string($contents) || '' === $contents) {
            throw new \RuntimeException('PrestaShop rendered an empty PDF.');
        }

        return $contents;
    }
}
