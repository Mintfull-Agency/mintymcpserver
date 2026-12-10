<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Export\ExportStore;
use Mintfull\MintyMcpServer\Export\OrderDocuments;
use Mintfull\MintyMcpServer\Extension\ExtensionLoader;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Order\OrderDocumentExporter;
use Mintfull\MintyMcpServer\Order\OrderPdfRenderer;
use Mintfull\MintyMcpServer\Repository\OrderRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;

final class OrderExportTools implements ToolProviderInterface
{
    /**
     * @param \Closure(AuthContext): OrderDocumentExporter $exporterFor
     */
    public function __construct(private readonly \Closure $exporterFor)
    {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(static function (AuthContext $ctx) use ($db, $logger): OrderDocumentExporter {
            $extensions = ExtensionLoader::createDefault();

            return new OrderDocumentExporter(
                new OrderRepository($db),
                new OrderPdfRenderer(),
                ExportStore::createDefault(),
                $logger,
                static function (int $idOrder): ?object {
                    $order = new \Order($idOrder);

                    return \Validate::isLoadedObject($order) ? $order : null;
                },
                static function (object $order, OrderDocuments $documents, int $idShop) use ($extensions): void {
                    $extensions->collectOrderDocuments($order, $documents, $idShop);
                },
                static fn (string $id): string => \Context::getContext()->link->getModuleLink('mintymcpserver', 'export', ['id' => $id], true, null, $ctx->idShop),
                OrderDocumentExporter::timeBudget((int) ini_get('max_execution_time'))
            );
        });
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'orders_export_documents',
                'Export order documents',
                'Builds one zip archive with the documents of up to 50 orders (25 by default): a folder per order with its PDF invoice, '
                . 'delivery slip and credit slips as the back office renders them, plus the files other modules add for the order '
                . '(print files, labels...), and manifest.json. Answers a download link valid one hour, what each order got, and what is '
                . 'missing and why. Orders are taken by increasing id: for many orders, call again with cursor=next_cursor and the same '
                . 'filters until has_more is false (a call may export fewer orders than asked, to stay within the time of one request). Read only: nothing changes in the shop, no invoice is created. The documents hold '
                . 'customer names and addresses, hence personal_data.read.',
                [
                    'order_ids' => Schema::idList('Only these orders (50 at most).'),
                    'date_from' => Schema::dateTime('Orders placed on or after.'),
                    'date_to' => Schema::dateTime('Orders placed on or before.'),
                    'valid' => Schema::boolean('Only orders counted in sales (paid or being processed): true by default, false for the others.'),
                    'documents' => [
                        'type' => 'array',
                        'items' => ['type' => 'string', 'enum' => OrderPdfRenderer::TYPES],
                        'description' => 'PrestaShop documents to include: invoice (default), delivery_slip, credit_slip. An empty list keeps only the files of other modules.',
                    ],
                    'include_module_documents' => Schema::boolean('Add the files of other modules (default true).'),
                    'cursor' => Schema::integer('next_cursor of the previous call: continue after this order id.', 0),
                    'limit' => Schema::integer('Orders in this archive, 1 to 50 (default 25).', 1, OrderDocumentExporter::MAX_ORDERS),
                ],
                [],
                Capability::ORDERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->export($args, $ctx),
                alsoRequires: [Capability::PERSONAL_DATA_READ]
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function export(Args $args, AuthContext $ctx): array
    {
        $orderIds = $args->intList('order_ids', OrderDocumentExporter::MAX_ORDERS);
        $filters = [
            'date_from' => $args->dateTime('date_from'),
            'date_to' => $args->dateTime('date_to', true),
            // Asked by order id: every order given, valid or not, unless valid is said.
            'valid' => $args->bool('valid', null === $orderIds ? true : null),
        ];

        return ($this->exporterFor)($ctx)->export(
            $filters,
            $orderIds,
            $this->types($args),
            (bool) $args->bool('include_module_documents', true),
            (int) $args->int('cursor', 0, 0),
            (int) $args->int('limit', OrderDocumentExporter::DEFAULT_ORDERS, 1, OrderDocumentExporter::MAX_ORDERS),
            $ctx->idShop,
            $ctx->token->id
        );
    }

    /**
     * @return list<string>
     */
    private function types(Args $args): array
    {
        $raw = $args->raw('documents');
        if (null === $raw) {
            return [OrderPdfRenderer::INVOICE];
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentsException('Argument "documents" must be a list.', 'Pass ["invoice", "delivery_slip"].', ['documents' => 'invalid']);
        }
        $types = [];
        foreach ($raw as $type) {
            if (!is_string($type) || !in_array($type, OrderPdfRenderer::TYPES, true)) {
                throw new InvalidArgumentsException(
                    sprintf('Unknown document "%s".', is_scalar($type) ? (string) $type : gettype($type)),
                    'Use invoice, delivery_slip or credit_slip.',
                    ['documents' => 'invalid']
                );
            }
            $types[$type] = $type;
        }

        return array_values($types);
    }
}
