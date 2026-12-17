<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Catalog\CatalogWriter;
use Mintfull\MintyMcpServer\Catalog\FeatureRows;
use Mintfull\MintyMcpServer\Catalog\FeatureWriter;
use Mintfull\MintyMcpServer\Catalog\ProductMatcher;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\PromptDefinition;
use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Product features in bulk, from a file the user gives the agent (scores, labels,
 * capacities...), and the prompt that guides such an import.
 */
final class CatalogFeatureTools implements ToolProviderInterface, PromptProviderInterface
{
    private const SAMPLE = 20;
    private const LISTED = 100;
    private const KEYS = ['product_id', 'reference', 'ean13'];
    private const CREATE_RIGHT_HINT = 'Ask an administrator to create these features and values first (Catalog > Attributes & Features > Features), '
        . 'or to grant the right "features.create" to this connection (it needs the "Add" permission on that page in the employee profile).';

    public function __construct(
        private readonly FeatureWriter $features,
        private readonly ProductMatcher $matcher,
        private readonly CatalogWriter $catalog,
        private readonly LanguageResolver $languages,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new FeatureWriter(), new ProductMatcher(), new CatalogWriter(), new LanguageResolver(), $logger);
    }

    public function getTools(): array
    {
        $value = [
            'type' => 'object',
            'properties' => [
                'value' => ['type' => 'string', 'description' => 'Value text, in the shop language'],
                'custom' => ['type' => 'boolean', 'description' => 'true: a value of this product only (default false: a shared predefined value)'],
                'translations' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Custom values only: text by language ISO code'],
            ],
            'required' => ['value'],
        ];

        return [
            new ToolDefinition(
                'catalog_set_product_features',
                'Catalog: set product features',
                'Give products a value for a feature, in bulk: one row per product and feature, the product found by product_id, reference '
                . 'or ean13 (an EAN of a combination points to its product; references are compared case-insensitively). "value" is one '
                . 'shared value that replaces the former values of that feature on the product; exactly "" removes the feature from the '
                . 'product (a blank or null value is refused); the other features of the product are not touched. "values" instead gives '
                . 'the exact list of values (custom ones too), as undo_rows do. Features are shared by all shops: a product gets its value '
                . 'everywhere, so the employee must manage every shop of the products. Always run it first with dry_run true and report '
                . 'the products not found or ambiguous, the features and values that would be created, the notes, and the number of '
                . 'changes; wait for the user\'s go before running it with dry_run false. Creating features or shared values '
                . '(create_missing true) also needs the right "features.create". Up to 500 rows per call. The result gives undo_rows: the '
                . 'former values, to send back as rows to undo.',
                [
                    'rows' => [
                        'type' => 'array',
                        'maxItems' => FeatureRows::MAX_ROWS,
                        'description' => 'One row per product and feature, 500 at most.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'product_id' => ['type' => 'integer', 'minimum' => 1],
                                'reference' => ['type' => 'string'],
                                'ean13' => ['type' => 'string'],
                                'feature' => ['type' => 'string', 'description' => 'Feature name, as shown in the shop language'],
                                'value' => ['type' => 'string', 'description' => 'Value text; exactly "" removes the feature from the product'],
                                'values' => ['type' => 'array', 'items' => $value, 'description' => 'Instead of value: the exact list of values; [] removes the feature'],
                            ],
                            'required' => ['feature'],
                        ],
                    ],
                    'create_missing' => Schema::boolean('Create the features and shared values that do not exist yet (false by default).'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is written.', true),
                ],
                ['rows'],
                Capability::PRODUCTS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->setProductFeatures($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
        ];
    }

    public function getPrompts(): array
    {
        return [
            new PromptDefinition(
                'catalog_import_features',
                'Catalog: import features from a file',
                'Fill product features from the columns of a file (scores, labels, capacities...), optionally with a band computed from a score for the filters.',
                [['name' => 'conventions', 'description' => 'Feature names, value formats and bands the shop uses, if any', 'required' => false]],
                [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE],
                fn (array $arguments, AuthContext $ctx): string => self::importFeaturesPrompt(
                    (string) \Configuration::get('PS_SHOP_NAME', null, null, $ctx->idShop),
                    $arguments['conventions'] ?? ''
                )
            ),
        ];
    }

    public static function importFeaturesPrompt(string $shopName, string $conventions): string
    {
        $text = sprintf("Fill the product features of the shop \"%s\" from the file I give you.\n\n", $shopName);
        if ('' !== trim($conventions)) {
            $text .= "CONVENTIONS OF THE SHOP (follow them exactly)\n" . trim($conventions) . "\n\n";
        }
        $text .= "RULES\n"
            . "- One feature per column I want imported, named as I say (or as the conventions say). Values are written exactly as agreed, the same way for every product.\n"
            . "- When I ask for a band derived from a score (for the filters), compute it from the lower bounds I give; ask me for them if I did not.\n"
            . "- A product without a value in the file gets no row for that feature: never invent one, and never send a blank value (only an explicit \"\" removes a feature, and only when I ask for it).\n\n";
        $text .= "STEPS\n"
            . "1. Read the file and tell me which column identifies the product (EAN, reference or name), how many products it lists, and which column you would write into which feature, with an example value. Wait for my go on this mapping.\n"
            . "2. Prefer the EAN (ean13), then the reference. A product known only by its name: find it with catalog_find_products (name_contains) and list the doubtful ones for me.\n"
            . "3. Build the rows and call catalog_set_product_features with dry_run true, 500 rows per call. Report the products not found or ambiguous, the features and values that would be created, the notes, and the number of changes.\n"
            . "4. Wait for my go, then send the same rows with dry_run false (create_missing true if features or values must be created).\n"
            . "5. Keep the undo_rows of every call: sending them back as rows puts the former values back.\n"
            . "6. Finish with the number of products updated and the list of the products of the file that were not found.\n";

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function setProductFeatures(Args $args, AuthContext $ctx): array
    {
        $rawRows = $args->raw('rows');
        if (!is_array($rawRows) || !array_is_list($rawRows)) {
            throw new InvalidArgumentsException(
                'Argument "rows" must be an array of {product_id | reference | ean13, feature, value | values}.',
                null,
                ['rows' => 'not an array']
            );
        }
        $createMissing = (bool) $args->bool('create_missing', false);
        $dryRun = (bool) $args->bool('dry_run', true);
        $idShop = $ctx->idShop;
        $idLang = $ctx->idLang;
        $input = FeatureRows::fromArray($rawRows)->rows;

        // Features, by lowercased name.
        $featureIds = [];
        $missingFeatures = [];
        foreach ($input as $row) {
            $name = mb_strtolower($row['feature']);
            if (!array_key_exists($name, $featureIds)) {
                $featureIds[$name] = $this->features->find($row['feature'], $idLang);
                if (null === $featureIds[$name]) {
                    $missingFeatures[$name] = $row['feature'];
                }
            }
        }

        // Products, by key.
        $matches = [];
        foreach (self::KEYS as $by) {
            $keys = array_values(array_map(static fn (array $row): string => $row['key'], array_filter($input, static fn (array $row): bool => $row['by'] === $by)));
            $matches[$by] = $this->matcher->match($idShop, $by, $keys);
        }

        $notFound = [];
        $ambiguous = [];
        $duplicates = [];
        $planned = [];
        foreach ($input as $row) {
            $ids = $matches[$row['by']][$row['key']] ?? [];
            if ([] === $ids) {
                $notFound[] = $row['by'] . ' ' . $row['key'];
                continue;
            }
            if (count($ids) > 1) {
                $ambiguous[] = sprintf('%s %s (products %s)', $row['by'], $row['key'], implode(', ', $ids));
                continue;
            }
            $slot = $ids[0] . '|' . mb_strtolower($row['feature']);
            if (isset($planned[$slot])) {
                $duplicates[] = sprintf('product %d, %s', $ids[0], $row['feature']);
            }
            $planned[$slot] = ['product' => $ids[0], 'feature' => $row['feature'], 'values' => $this->withLanguageIds($row['values'], $idShop, $idLang)];
        }

        $known = array_values(array_filter($featureIds));
        $current = $this->features->current(array_values(array_unique(array_column($planned, 'product'))), $known, $idLang);
        $changes = [];
        $newValues = [];
        $unchanged = 0;
        foreach ($planned as $change) {
            $idFeature = $featureIds[mb_strtolower($change['feature'])];
            $before = null === $idFeature ? [] : ($current[$change['product']][$idFeature] ?? []);
            $beforeValues = array_map(static fn (array $entry): array => ['value' => $entry['value'], 'custom' => $entry['custom'], 'translations' => []], $before);
            if (FeatureRows::sameValues($beforeValues, $change['values'])) {
                ++$unchanged;
                continue;
            }
            foreach ($change['values'] as $value) {
                if (!$value['custom'] && (null === $idFeature || null === $this->features->findValue($idFeature, $value['value'], $idLang))) {
                    $newValues[$change['feature']][$value['value']] = true;
                }
            }
            $changes[] = $change + ['before' => $before];
        }

        $valuesToCreate = [];
        foreach ($newValues as $name => $values) {
            $valuesToCreate[] = ['feature' => $name, 'values' => count($values), 'sample' => array_slice(array_keys($values), 0, 10)];
        }
        $products = array_values(array_unique(array_column($changes, 'product')));
        $needsCreation = [] !== $missingFeatures || [] !== $valuesToCreate;
        $canCreate = $ctx->can(Capability::FEATURES_CREATE);
        // feature_product is shared by every shop of a product; a new feature is attached to every shop.
        $shops = $this->catalog->productShops($products);
        if ([] !== $missingFeatures) {
            $shops = array_values(array_unique(array_merge($shops, $this->features->shopIds())));
        }
        $refusal = self::shopRefusal($shops, $ctx);

        $report = [
            'rows' => count($input),
            'not_found' => ['count' => count($notFound), 'list' => array_slice($notFound, 0, self::LISTED)],
            'ambiguous' => ['count' => count($ambiguous), 'list' => array_slice($ambiguous, 0, self::LISTED)],
            'duplicate_rows' => array_slice($duplicates, 0, self::LISTED),
            'unchanged' => $unchanged,
            'features_to_create' => array_values($missingFeatures),
            'values_to_create' => $valuesToCreate,
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            $notes = [];
            if ($needsCreation) {
                $notes[] = $canCreate
                    ? 'Some features or values do not exist yet: the real run needs create_missing true, once the user agreed to create them.'
                    : 'Some features or values do not exist yet, and creating them needs the right "features.create", which this connection '
                        . 'does not have: the real run will be refused. ' . self::CREATE_RIGHT_HINT;
            }
            if (null !== $refusal) {
                $notes[] = sprintf('Not allowed for your account: %s %s', $refusal->getMessage(), (string) $refusal->hint());
            }
            $sample = array_map(static fn (array $change): array => [
                'product' => $change['product'],
                'feature' => $change['feature'],
                'value' => FeatureRows::display($change['values']),
                'before' => FeatureRows::display(array_map(static fn (array $e): array => ['value' => $e['value'], 'custom' => $e['custom'], 'translations' => []], $change['before'])),
            ], array_slice($changes, 0, self::SAMPLE));

            return $report + ['notes' => $notes, 'would_change' => count($changes), 'sample' => $sample];
        }
        if (!$createMissing && $needsCreation) {
            throw new InvalidArgumentsException(
                'Some features or values do not exist yet: run it again with create_missing true, once the user agreed to create them.',
                'Nothing was written. Show the user features_to_create and values_to_create from the dry run first.',
                ['create_missing' => 'required to create features or values']
            );
        }
        if ($needsCreation && !$canCreate) {
            throw new ForbiddenException(
                'Creating features or feature values needs the right "features.create", which this connection does not have.',
                self::CREATE_RIGHT_HINT . ' Nothing was written.'
            );
        }
        if (null !== $refusal) {
            throw $refusal;
        }

        // Undo data first: the former custom values are deleted by the write, with their translations.
        $undoByChange = $this->undoRows($changes, $idShop);
        $undo = [];
        $valueIds = [];
        foreach ($changes as $i => $change) {
            try {
                $name = mb_strtolower($change['feature']);
                $featureIds[$name] ??= $this->features->create($change['feature']);
                $idFeature = (int) $featureIds[$name];
                $ids = [];
                foreach ($change['values'] as $value) {
                    $ids[] = $value['custom']
                        ? $this->features->createCustomValue($idFeature, $value['value'], $value['texts'])
                        : ($valueIds[$idFeature][$value['value']]
                            ??= ($this->features->findValue($idFeature, $value['value'], $idLang) ?? $this->features->createValue($idFeature, $value['value'])));
                }
                $this->features->set($change['product'], $idFeature, $ids);
            } catch (\Throwable $e) {
                throw $this->stopped($e, $change, $undo, $undoByChange[$i], $ctx);
            }
            $undo[] = $undoByChange[$i];
        }
        if ([] !== $changes) {
            $this->logger->info(sprintf('catalog_set_product_features: %d feature values written on %d products', count($changes), count($products)), [
                'id_shop' => $idShop,
                'id_employee' => (int) $ctx->employee->id,
                'product_ids' => implode(',', $products),
                'created_features' => implode(', ', $missingFeatures),
            ]);
        }

        $result = $report + ['changed' => count($changes), 'products' => count($products), 'undo_rows' => $undo, 'notes' => []];
        try {
            $this->catalog->notify($products);
        } catch (\Throwable $e) {
            $this->logger->error('catalog_set_product_features: actionProductSave hook failed after the write: ' . $e->getMessage(), [
                'id_shop' => $idShop,
                'file' => $e->getFile() . ':' . $e->getLine(),
            ], (int) $ctx->employee->id);
            $result['notes'][] = 'Everything above was saved, but a module failed on the "product saved" signal: search index or caches may lag. Details are in Advanced Parameters > Logs.';
        }

        return $result;
    }

    /**
     * The translations of custom values, from ISO codes to language ids of the shop.
     *
     * @param list<array{value: string, custom: bool, translations: array<string, string>}> $values
     *
     * @return list<array{value: string, custom: bool, translations: array<string, string>, texts: array<int, string>}>
     */
    private function withLanguageIds(array $values, int $idShop, int $idLang): array
    {
        $result = [];
        foreach ($values as $value) {
            $texts = [];
            foreach ($value['translations'] as $iso => $text) {
                $texts[$this->languages->resolveIdLang($iso, $idShop, $idLang)] = $text;
            }
            $texts[$idLang] = $value['value'];
            $result[] = $value + ['texts' => $texts];
        }

        return $result;
    }

    /**
     * Rows that put the former values back, one per change, in the long "values" form: several
     * values, and custom ones with their texts in every language of the shop.
     *
     * @param list<array{product: int, feature: string, before: list<array{id: int, value: string, custom: bool}>}> $changes
     *
     * @return list<array{product_id: int, feature: string, values: list<array<string, mixed>>}>
     */
    private function undoRows(array $changes, int $idShop): array
    {
        $customIds = [];
        foreach ($changes as $change) {
            foreach ($change['before'] as $entry) {
                if ($entry['custom']) {
                    $customIds[] = $entry['id'];
                }
            }
        }
        $isoCodes = array_column($this->languages->languages($idShop), 'iso_code', 'id_lang');

        return self::buildUndoRows($changes, $this->features->texts($customIds), $isoCodes);
    }

    /**
     * @param list<array{product: int, feature: string, before: list<array{id: int, value: string, custom: bool}>}> $changes
     * @param array<int, array<int, string>> $customTexts text by language id, by value id
     * @param array<int, string> $isoCodes ISO code by language id, the shop's active languages
     *
     * @return list<array{product_id: int, feature: string, values: list<array<string, mixed>>}>
     */
    public static function buildUndoRows(array $changes, array $customTexts, array $isoCodes): array
    {
        $rows = [];
        foreach ($changes as $change) {
            $values = [];
            foreach ($change['before'] as $entry) {
                if (!$entry['custom']) {
                    if ('' !== trim($entry['value'])) {
                        $values[] = ['value' => $entry['value'], 'custom' => false];
                    }
                    continue;
                }
                $translations = [];
                foreach ($customTexts[$entry['id']] ?? [] as $idLang => $text) {
                    if (isset($isoCodes[$idLang]) && '' !== trim($text)) {
                        $translations[$isoCodes[$idLang]] = $text;
                    }
                }
                $main = '' !== trim($entry['value']) ? $entry['value'] : (string) (array_values($translations)[0] ?? '');
                if ('' !== trim($main)) {
                    $values[] = ['value' => $main, 'custom' => true, 'translations' => $translations];
                }
            }
            $rows[] = ['product_id' => $change['product'], 'feature' => $change['feature'], 'values' => $values];
        }

        return $rows;
    }

    /**
     * The batch stopped on one row: the agent learns what was already written, and how to undo it.
     *
     * @param array{product: int, feature: string} $change
     * @param list<array<string, mixed>> $undo undo rows of the changes already written
     * @param array<string, mixed> $failedUndo undo row of the failing change, which may be half-written
     */
    private function stopped(\Throwable $e, array $change, array $undo, array $failedUndo, AuthContext $ctx): ToolException
    {
        $this->logger->error(sprintf('catalog_set_product_features: stopped at product %d, feature "%s": %s', $change['product'], $change['feature'], $e->getMessage()), [
            'id_shop' => $ctx->idShop,
            'written' => count($undo),
            'file' => $e->getFile() . ':' . $e->getLine(),
        ], (int) $ctx->employee->id);
        $reason = $e instanceof ToolException ? $e->getMessage() : 'PrestaShop refused the write (details in Advanced Parameters > Logs).';
        $undo[] = $failedUndo;

        return new ToolException(
            sprintf(
                'Stopped at product %d, feature "%s": %s %d change(s) were written before it; the rows after it were not. undo_rows (the failing row included, it may be half-written): %s',
                $change['product'],
                $change['feature'],
                $reason,
                count($undo) - 1,
                (string) json_encode($undo, JSON_UNESCAPED_UNICODE)
            ),
            'Send these undo_rows back with dry_run false to put the former values back, or fix the cause and send the remaining rows.'
        );
    }

    /**
     * The refusal the multistore rule gives for these shops, without throwing it: a dry run reports it.
     *
     * @param list<int> $shopIds
     */
    private static function shopRefusal(array $shopIds, AuthContext $ctx): ?ForbiddenException
    {
        try {
            ShopAuthority::assertManagesAll($shopIds, $ctx->employee, 'product feature');
        } catch (ForbiddenException $e) {
            return $e;
        }

        return null;
    }
}
