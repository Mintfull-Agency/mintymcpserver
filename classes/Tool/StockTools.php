<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Stock\MovementFilter;
use Mintfull\MintyMcpServer\Stock\StockGateway;
use Mintfull\MintyMcpServer\Stock\StockRepository;
use Mintfull\MintyMcpServer\Stock\StockService;
use Mintfull\MintyMcpServer\Stock\StockWriter;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Stock of the shop of the token, as Catalog > Stock shows it: quantities per combination,
 * what runs low, the movement history, and setting a quantity.
 */
final class StockTools implements ToolProviderInterface
{
    private const SHARED_HELP = 'When the shop group shares its stock, one quantity serves every shop of the group.';

    public function __construct(
        private readonly StockService $stock,
        private readonly StockWriter $writer,
        private readonly LanguageResolver $languages,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $repository = new StockRepository($db);
        $service = new StockService($repository);

        return new self($service, new StockWriter($repository, $service, new StockGateway($logger), $logger), new LanguageResolver());
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'stock_get',
                'Stock: one product',
                'Quantities of one product on this shop, per combination when it has some: available (what the shop sells against), '
                . 'physical, reserved by orders not shipped yet, location, low stock level and whether the line is under it. ' . self::SHARED_HELP,
                ['product_id' => Schema::id('Product id (see products_search).'), 'language' => Schema::language()],
                ['product_id'],
                Capability::STOCK_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getStock($args, $ctx)
            ),
            new ToolDefinition(
                'stock_list_low',
                'Stock: low stock',
                'Products without combinations and combinations at or under a quantity, lowest first: a product with combinations is listed '
                . 'per combination, since its total can hide a missing size. Without threshold, each line is compared with its own low stock '
                . 'level (0 when none is set). Enabled products only unless include_inactive is true.',
                [
                    'threshold' => Schema::integer('List the lines at or under this quantity. Omit it to use each line\'s own low stock level.', 0),
                    'include_inactive' => Schema::boolean('Also list disabled products (default false).'),
                    'category_id' => Schema::id('Only the products associated with this category.'),
                    'supplier_id' => Schema::id('Only the products of this default supplier.'),
                    'language' => Schema::language(),
                ] + Schema::pagination(),
                [],
                Capability::STOCK_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listLow($args, $ctx)
            ),
            new ToolDefinition(
                'stock_list_movements',
                'Stock: movements',
                'Stock movements of this shop, newest first, as the Movements tab of Catalog > Stock: who changed a quantity, when, by how much '
                . 'and why (signed quantity: -2 for two sold). Filter by product, combination, movement type (reasons in the answer), employee '
                . 'or period. ' . self::SHARED_HELP . ' Shared stock shows the movements of the whole group.',
                [
                    'product_id' => Schema::id('Only the movements of this product.'),
                    'combination_id' => Schema::id('Only the movements of this combination of product_id (see stock_get).'),
                    'reason_id' => Schema::id('Only this movement type (see reasons in a previous answer).'),
                    'employee_id' => Schema::id('Only the movements made by this employee.'),
                    'date_from' => Schema::date('First day (inclusive).'),
                    'date_to' => Schema::date('Last day (inclusive).'),
                    'language' => Schema::language(),
                ] + Schema::pagination(),
                [],
                Capability::STOCK_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listMovements($args, $ctx)
            ),
            new ToolDefinition(
                'stock_set_quantity',
                'Stock: set a quantity',
                'Set the available quantity of a product without combinations, or of one combination, as Catalog > Stock does: the change '
                . 'is saved as a stock movement in your employee name. Give quantity (the new total) or delta (a movement, + or -). '
                . 'Always run it first with dry_run true (the default) and confirm the change with the user. A delta is not replayable: '
                . 'if an answer is lost, check with stock_get before trying again. ' . self::SHARED_HELP . ' Changing a shared stock '
                . 'needs all_shops true (tell the user which shops it touches first) and an employee account allowed on each of them.',
                [
                    'product_id' => Schema::id('Product id (see products_search).'),
                    'combination_id' => Schema::id('Combination to change, required for a product with combinations (see stock_get).'),
                    'quantity' => Schema::integer('New available quantity.', 0, StockWriter::MAX_QUANTITY),
                    'delta' => Schema::integer('Movement to apply instead: positive adds, negative removes.', -StockWriter::MAX_QUANTITY, StockWriter::MAX_QUANTITY),
                    'all_shops' => Schema::boolean('Allow the change of a stock shared with other shops of the group.'),
                    'dry_run' => Schema::boolean('true (default): report what would change, write nothing.', true),
                ],
                ['product_id'],
                Capability::STOCK_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->writer->setQuantity(
                    $args->requireInt('product_id', 1),
                    $args->int('combination_id', null, 1),
                    $args->int('quantity', null, 0, StockWriter::MAX_QUANTITY),
                    $args->int('delta', null, -StockWriter::MAX_QUANTITY, StockWriter::MAX_QUANTITY),
                    (bool) $args->bool('all_shops', false),
                    (bool) $args->bool('dry_run', true),
                    $ctx->employee,
                    $ctx->idShop,
                    $ctx->idLang
                ),
                readOnly: false,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getStock(Args $args, AuthContext $ctx): array
    {
        $idProduct = $args->requireInt('product_id', 1);
        $idLang = $this->idLang($args, $ctx);

        return $this->withLanguage($ctx, $idLang, $this->stock->productStock($idProduct, $ctx->idShop, $idLang));
    }

    /**
     * @return array<string, mixed>
     */
    private function listLow(Args $args, AuthContext $ctx): array
    {
        $threshold = $args->int('threshold', null, 0, StockWriter::MAX_QUANTITY);
        $includeInactive = (bool) $args->bool('include_inactive', false);
        $idCategory = $args->int('category_id', null, 1);
        $idSupplier = $args->int('supplier_id', null, 1);
        $limit = $args->limit();
        $offset = $args->offset();
        $idLang = $this->idLang($args, $ctx);

        return $this->withLanguage($ctx, $idLang, $this->stock->lowStock(
            $threshold,
            $includeInactive,
            $idCategory,
            $idSupplier,
            $ctx->idShop,
            $idLang,
            $limit,
            $offset
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function listMovements(Args $args, AuthContext $ctx): array
    {
        $filter = new MovementFilter(
            $args->int('product_id', null, 1),
            $args->int('combination_id', null, 1),
            $args->int('reason_id', null, 1),
            $args->int('employee_id', null, 1),
            $args->dateTime('date_from'),
            $args->dateTime('date_to', true)
        );
        $limit = $args->limit();
        $offset = $args->offset();
        $idLang = $this->idLang($args, $ctx);

        return $this->withLanguage($ctx, $idLang, $this->stock->movements($filter, $ctx->idShop, $idLang, $limit, $offset));
    }

    private function idLang(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language', null, 8), $ctx->idShop, $ctx->idLang);
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function withLanguage(AuthContext $ctx, int $idLang, array $result): array
    {
        return $result + ['language' => $this->languages->isoCode($idLang, $ctx->idShop)];
    }
}
