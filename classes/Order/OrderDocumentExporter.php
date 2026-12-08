<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Export\ExportBundle;
use Mintfull\MintyMcpServer\Export\ExportStore;
use Mintfull\MintyMcpServer\Export\OrderDocuments;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\OrderRepository;

/**
 * Builds one zip archive with the documents of a page of orders: one folder per order with the
 * PDFs of PrestaShop and the files added by other modules, plus manifest.json.
 *
 * Orders are taken by increasing id after a cursor, a page at a time, so that hundreds of orders
 * are exported in a few calls, each within the time of a PHP request.
 */
class OrderDocumentExporter
{
    public const MAX_ORDERS = 50;
    public const DEFAULT_ORDERS = 25;

    /**
     * @param \Closure(int): ?object $loadOrder the \Order, null when it cannot be loaded
     * @param \Closure(object, OrderDocuments, int): void $collectFromModules runs actionMintyMcpServerOrderDocuments
     * @param \Closure(string): string $downloadUrl link of an archive from its id
     */
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderPdfRenderer $renderer,
        private readonly ExportStore $store,
        private readonly ModuleLogger $logger,
        private readonly \Closure $loadOrder,
        private readonly \Closure $collectFromModules,
        private readonly \Closure $downloadUrl,
    ) {
    }

    /**
     * @param array{date_from?: ?string, date_to?: ?string, valid?: ?bool} $filters
     * @param list<int>|null $orderIds
     * @param list<string> $types document types of OrderPdfRenderer::TYPES
     *
     * @return array<string, mixed>
     */
    public function export(array $filters, ?array $orderIds, array $types, bool $withModules, int $afterId, int $limit, int $idShop, int $idToken): array
    {
        $limit = max(1, min(self::MAX_ORDERS, $limit));
        $rows = $this->orders->forExport($filters, $orderIds, $idShop, $afterId, $limit + 1);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $bundle = new ExportBundle();
        $summaries = [];
        foreach ($rows as $row) {
            $documents = new OrderDocuments(
                $bundle,
                $row['id_order'],
                $row['reference'],
                ExportBundle::safeName($row['reference'] . '-' . $row['id_order'], (string) $row['id_order'])
            );
            foreach ($types as $type) {
                $this->addPdfs($documents, $type);
            }
            if ($withModules) {
                $order = ($this->loadOrder)($row['id_order']);
                if (null !== $order) {
                    ($this->collectFromModules)($order, $documents, $idShop);
                }
            }
            $summaries[] = $documents->summary();
        }

        $nextCursor = $hasMore && [] !== $rows ? $rows[count($rows) - 1]['id_order'] : null;
        $totals = [
            'orders' => count($summaries),
            'files' => array_sum(array_map(static fn (array $s): int => count($s['files']), $summaries)),
            'links' => array_sum(array_map(static fn (array $s): int => count($s['links']), $summaries)),
            'missing' => array_sum(array_map(static fn (array $s): int => count($s['missing']), $summaries)),
        ];

        $download = null;
        if (!$bundle->isEmpty()) {
            $first = $rows[0]['id_order'];
            $last = $rows[count($rows) - 1]['id_order'];
            $export = $this->store->save(
                $bundle,
                ['generated_at' => date('c'), 'id_shop' => $idShop, 'documents' => $types, 'orders' => $summaries],
                $idShop,
                $idToken,
                'orders-' . $first . ($first === $last ? '' : '-' . $last)
            );
            $download = [
                'url' => ($this->downloadUrl)($export->id),
                'file_name' => $export->fileName,
                'size_bytes' => $export->size,
                'expires_at' => $export->expiresAt->format('Y-m-d H:i:s'),
            ];
        }

        return [
            'download' => $download,
            'orders' => $summaries,
            'totals' => $totals,
            'has_more' => $hasMore,
            'next_cursor' => $nextCursor,
            'hint' => self::hint($download, $hasMore, $nextCursor, [] === $rows),
        ];
    }

    private function addPdfs(OrderDocuments $documents, string $type): void
    {
        try {
            $result = $this->renderer->render($documents->idOrder(), $type);
        } catch (\Throwable $e) {
            $this->logger->error('Export: the ' . $type . ' PDF of an order could not be rendered: ' . $e->getMessage(), [
                'id_order' => $documents->idOrder(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $documents->addMissing($type, 'PrestaShop could not render the PDF (details in the module log).');

            return;
        }
        foreach ($result['files'] as $file) {
            $documents->addFile($file['name'], $file['contents']);
        }
        if (null !== $result['missing']) {
            $documents->addMissing($type, $result['missing']);
        }
    }

    /**
     * @param array<string, mixed>|null $download
     */
    private static function hint(?array $download, bool $hasMore, ?int $nextCursor, bool $noOrder): string
    {
        if ($noOrder) {
            return 'No order matches: nothing to export.';
        }
        $parts = [];
        if (null !== $download) {
            $parts[] = 'Download the archive within one hour (the link needs no login; it dies with this connection, so do not share it).';
        } else {
            $parts[] = 'No file was produced for these orders: see missing.';
        }
        if ($hasMore) {
            $parts[] = sprintf('More orders match: call again with cursor=%d and the same filters.', (int) $nextCursor);
        }

        return implode(' ', $parts);
    }
}
