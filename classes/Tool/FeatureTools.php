<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\CatalogStructure\FeatureRepository;
use Mintfull\MintyMcpServer\CatalogStructure\FeatureService;
use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\CatalogStructure\TextInput;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Product features ("caractéristiques") and their predefined values: read, create, rename,
 * reorder and delete them. Giving products their values is catalog_set_product_features.
 */
final class FeatureTools implements ToolProviderInterface
{
    private const SAMPLE = 20;
    private const FEATURE = 'feature';
    private const FEATURE_HINT = 'Find the feature with features_list.';
    private const VALUE_HINT = 'Find the value with feature_get.';
    private const SHARED = 'A feature and its values are shared by every shop the feature is on: a change on a feature other shops also have '
        . 'is refused unless all_shops is true (tell the user which shops first), and your account must manage each of those shops.';

    public function __construct(
        private readonly FeatureRepository $features,
        private readonly FeatureService $service,
        private readonly ShopScope $scope,
        private readonly TextInput $texts,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $features = new FeatureRepository($db);

        return new self($features, new FeatureService($db, $features), new ShopScope(new ShopLinks($db)), new TextInput(new LanguageResolver()), $logger);
    }

    public function getTools(): array
    {
        $language = Schema::language();
        $plainLanguage = Schema::string('Language ISO code of a plain-string text. Defaults to the shop default language.');
        $allShops = Schema::boolean('Allow the change on a feature other shops also have (ask the user first).');

        return [
            new ToolDefinition(
                'features_list',
                'Features: list',
                'Product features of this shop (Material, Capacity...), in their order, with their number of predefined values and of products. '
                . 'Read one with feature_get to see its values.',
                ['query' => Schema::string('Filter on the name.'), 'language' => $language] + Schema::pagination(50, 200),
                [],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listFeatures($args, $ctx)
            ),
            new ToolDefinition(
                'feature_get',
                'Features: read one',
                'A feature with its name in every language, the shops it is on, how many products have it, and its values in their order '
                . '(text in every language, number of products). Custom values (one product each) only with include_custom.',
                [
                    'feature_id' => Schema::id('Feature id (see features_list).'),
                    'include_custom' => Schema::boolean('Also list the custom values typed on single products (default false).'),
                    'language' => $language,
                ] + Schema::pagination(100, 500),
                ['feature_id'],
                Capability::PRODUCTS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getFeature($args, $ctx)
            ),
            new ToolDefinition(
                'feature_create',
                'Features: create',
                'Create a feature on this shop (or on every shop with all_shops). A plain-string name fills every language; an object keyed by ISO code '
                . 'sets each language. Returns the existing feature when one already has that name. Ask the user to confirm the name first.',
                [
                    'name' => Schema::translatable('Name, e.g. "Material".'),
                    'position' => Schema::integer('1-based place among the features of this shop. Last when omitted.', 1),
                    'all_shops' => Schema::boolean('Create it on every shop (your account must manage them all).'),
                ],
                ['name'],
                Capability::FEATURES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createFeature($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'feature_update',
                'Features: edit',
                'Rename a feature (a plain-string name changes the language given in "language") or change its place. ' . self::SHARED,
                [
                    'feature_id' => Schema::id('Feature id.'),
                    'name' => Schema::translatable('Name.'),
                    'position' => Schema::integer('1-based place among the features of this shop.', 1),
                    'language' => $plainLanguage,
                    'all_shops' => $allShops,
                ],
                ['feature_id'],
                Capability::FEATURES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateFeature($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'feature_delete',
                'Features: delete',
                'Delete a feature with all its values: every product loses it. Always run it first with dry_run true, tell the user how many '
                . 'products lose it, and wait for their go. Cannot be undone. A feature other shops also have, or that products of other shops have, is deleted there too: '
                . 'refused unless all_shops is true.',
                [
                    'feature_id' => Schema::id('Feature id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.', true),
                    'all_shops' => $allShops,
                ],
                ['feature_id'],
                Capability::FEATURES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->deleteFeature($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
            new ToolDefinition(
                'feature_value_create',
                'Features: create a value',
                'Add a predefined value to a feature. A plain-string value fills every language. Returns the existing value when the feature '
                . 'already has one with that text. ' . self::SHARED,
                [
                    'feature_id' => Schema::id('Feature id.'),
                    'value' => Schema::translatable('Value, e.g. "Cotton".'),
                    'position' => Schema::integer('1-based place among the values of the feature. Last when omitted.', 1),
                    'all_shops' => $allShops,
                ],
                ['feature_id', 'value'],
                Capability::FEATURES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createValue($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'feature_value_update',
                'Features: edit a value',
                'Change the text of a predefined feature value (every product with it shows the new text) or its place. A plain-string value changes '
                . 'the language given in "language". Custom values belong to one product: change them with catalog_set_product_features. ' . self::SHARED,
                [
                    'feature_value_id' => Schema::id('Value id (see feature_get).'),
                    'value' => Schema::translatable('Value.'),
                    'position' => Schema::integer('1-based place among the values of the feature.', 1),
                    'language' => $plainLanguage,
                    'all_shops' => $allShops,
                ],
                ['feature_value_id'],
                Capability::FEATURES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateValue($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'feature_value_delete',
                'Features: delete a value',
                'Delete a feature value: every product with it loses it. Always run it first with dry_run true, tell the user how many products '
                . 'lose it, and wait for their go. Cannot be undone. ' . self::SHARED,
                [
                    'feature_value_id' => Schema::id('Value id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.', true),
                    'all_shops' => $allShops,
                ],
                ['feature_value_id'],
                Capability::FEATURES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->deleteValue($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function listFeatures(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->texts->idLang($args, $ctx);
        $query = $args->string('query', null, 128);

        return [
            'features' => $this->features->features($ctx->idShop, $idLang, $query, $args->limit(50, 200), $args->offset()),
            'total' => $this->features->featuresCount($ctx->idShop, $idLang, $query),
            'language' => $this->texts->isoCode($idLang, $ctx),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function getFeature(Args $args, AuthContext $ctx): array
    {
        $idFeature = $args->requireInt('feature_id', 1);
        $idLang = $this->texts->idLang($args, $ctx);
        $withCustom = (bool) $args->bool('include_custom', false);
        $feature = $this->loadFeature($idFeature, $ctx);
        $values = $this->features->values($idFeature, $ctx->idShop, $idLang, $withCustom, $args->limit(100, 500), $args->offset());
        $texts = $this->features->valueTexts(array_map(static fn (array $value): int => $value['id_feature_value'], $values));
        foreach ($values as $i => $value) {
            $values[$i]['translations'] = $texts[$value['id_feature_value']] ?? [];
        }

        return [
            'feature' => [
                'id_feature' => $idFeature,
                'position' => $feature['position'] + 1,
                'translations' => $this->features->featureTexts($idFeature),
                'products_count_all_shops' => $this->features->productsCount($idFeature, null),
                'shops' => $this->scope->describe($this->scope->links()->shopsOf('feature', $idFeature)),
            ],
            'values' => $values,
            'values_total' => $this->features->valuesCount($idFeature, $withCustom),
            'language' => $this->texts->isoCode($idLang, $ctx),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createFeature(Args $args, AuthContext $ctx): array
    {
        $names = (array) $this->texts->forCreation($args, 'name', $ctx, 128);
        $position = $args->int('position', null, 1);
        $existing = $this->features->featureNamed((string) ($names[$ctx->idLang] ?? reset($names)), $ctx->idLang);
        if (null !== $existing) {
            return [
                'created' => false,
                'id_feature' => $existing,
                'on_this_shop' => $this->scope->links()->isOnShop('feature', $existing, $ctx->idShop),
                'note' => 'A feature of that name already exists: it was not created again.',
            ];
        }
        $shops = $this->scope->creationShops($ctx, (bool) $args->bool('all_shops', false), self::FEATURE);

        $idFeature = $this->service->createFeature($names, $shops);
        if (null !== $position) {
            $this->service->moveFeature($idFeature, $ctx->idShop, $position);
        }
        $this->log(sprintf('Feature %d created on shops %s', $idFeature, implode(',', $shops)), $ctx, ['id_feature' => $idFeature]);

        return ['created' => true, 'id_feature' => $idFeature, 'shops' => $this->scope->describe($shops)];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateFeature(Args $args, AuthContext $ctx): array
    {
        $idFeature = $args->requireInt('feature_id', 1);
        $idLang = $this->texts->idLang($args, $ctx);
        $this->loadFeature($idFeature, $ctx);
        $names = $this->texts->forUpdate($args, 'name', $ctx, $idLang, 128);
        $position = $args->int('position', null, 1);
        if (null === $names && null === $position) {
            throw new InvalidArgumentsException('Nothing to change: give name or position.');
        }
        foreach ($names ?? [] as $lang => $name) {
            $taken = $this->features->featureNamed($name, (int) $lang);
            if (null !== $taken && $taken !== $idFeature) {
                throw new InvalidArgumentsException(sprintf('Feature #%d already has the name "%s".', $taken, $name), 'Pick another name.');
            }
        }
        $others = $this->scope->guardShared('feature', $idFeature, $ctx, (bool) $args->bool('all_shops', false), self::FEATURE, 'changing it');

        $before = $this->features->featureTexts($idFeature);
        if (null !== $names) {
            $this->service->updateFeature($idFeature, $ctx->idShop, $names);
        }
        if (null !== $position) {
            $this->service->moveFeature($idFeature, $ctx->idShop, $position);
        }
        $this->log(sprintf('Feature %d updated', $idFeature), $ctx, ['id_feature' => $idFeature]);

        return [
            'updated' => true,
            'id_feature' => $idFeature,
            'previous_translations' => $before,
            'translations' => $this->features->featureTexts($idFeature),
            'other_shops' => $this->scope->describe($others),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteFeature(Args $args, AuthContext $ctx): array
    {
        $idFeature = $args->requireInt('feature_id', 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $this->loadFeature($idFeature, $ctx);
        // Feature::delete() takes it off every product, whatever its shops: the shops of those products count too.
        $others = $this->scope->guardShared(
            'feature',
            $idFeature,
            $ctx,
            (bool) $args->bool('all_shops', false),
            self::FEATURE,
            'deleting it',
            $this->features->productShops($idFeature, null)
        );
        $valueIds = $this->features->valueIds($idFeature);

        $report = [
            'id_feature' => $idFeature,
            'translations' => $this->features->featureTexts($idFeature),
            'values_deleted' => count($valueIds),
            'products_losing_it' => $this->features->productsCount($idFeature, null),
            'products_sample' => $this->features->productsSample($idFeature, null, $ctx->idShop, $ctx->idLang, self::SAMPLE),
            'catalog_price_rules_left_without_effect' => $this->features->priceRulesOn($valueIds),
            'other_shops' => $this->scope->describe($others),
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report;
        }
        $this->service->deleteFeature($idFeature, $ctx->idShop, array_merge([$ctx->idShop], $others));
        $this->log(sprintf('Feature %d deleted with %d values', $idFeature, count($valueIds)), $ctx, ['id_feature' => $idFeature]);

        return $report + ['deleted' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function createValue(Args $args, AuthContext $ctx): array
    {
        $idFeature = $args->requireInt('feature_id', 1);
        $this->loadFeature($idFeature, $ctx);
        $values = (array) $this->texts->forCreation($args, 'value', $ctx, 255);
        $position = $args->int('position', null, 1);
        $existing = $this->features->valueNamed($idFeature, (string) ($values[$ctx->idLang] ?? reset($values)), $ctx->idLang);
        if (null !== $existing) {
            return ['created' => false, 'id_feature_value' => $existing, 'note' => 'The feature already has that value: it was not created again.'];
        }
        $others = $this->scope->guardShared('feature', $idFeature, $ctx, (bool) $args->bool('all_shops', false), self::FEATURE, 'adding a value to it');

        $idValue = $this->service->createValue($idFeature, $values);
        if (null !== $position) {
            $this->service->moveValue($idValue, $idFeature, $position);
        }
        $this->log(sprintf('Feature value %d created in feature %d', $idValue, $idFeature), $ctx, ['id_feature_value' => $idValue]);

        return ['created' => true, 'id_feature_value' => $idValue, 'id_feature' => $idFeature, 'other_shops' => $this->scope->describe($others)];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateValue(Args $args, AuthContext $ctx): array
    {
        $idValue = $args->requireInt('feature_value_id', 1);
        $idLang = $this->texts->idLang($args, $ctx);
        $value = $this->loadValue($idValue, $ctx);
        $texts = $this->texts->forUpdate($args, 'value', $ctx, $idLang, 255);
        $position = $args->int('position', null, 1);
        if (null === $texts && null === $position) {
            throw new InvalidArgumentsException('Nothing to change: give value or position.');
        }
        foreach ($texts ?? [] as $lang => $text) {
            $taken = $this->features->valueNamed($value['id_feature'], $text, (int) $lang, $idValue);
            if (null !== $taken) {
                throw new InvalidArgumentsException(sprintf('Value #%d of this feature already reads "%s".', $taken, $text), 'Pick another text, or delete the duplicate first.');
            }
        }
        $others = $this->scope->guardShared('feature', $value['id_feature'], $ctx, (bool) $args->bool('all_shops', false), self::FEATURE, 'changing one of its values');

        $before = $this->features->valueTexts([$idValue])[$idValue] ?? [];
        if (null !== $texts) {
            $this->service->updateValue($idValue, $texts);
        }
        if (null !== $position) {
            $this->service->moveValue($idValue, $value['id_feature'], $position);
        }
        $this->log(sprintf('Feature value %d updated', $idValue), $ctx, ['id_feature_value' => $idValue]);

        return [
            'updated' => true,
            'id_feature_value' => $idValue,
            'previous_translations' => $before,
            'translations' => $this->features->valueTexts([$idValue])[$idValue] ?? [],
            'products_showing_it' => $this->features->productsCount(null, $idValue),
            'other_shops' => $this->scope->describe($others),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteValue(Args $args, AuthContext $ctx): array
    {
        $idValue = $args->requireInt('feature_value_id', 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $value = $this->loadValue($idValue, $ctx);
        $others = $this->scope->guardShared(
            'feature',
            $value['id_feature'],
            $ctx,
            (bool) $args->bool('all_shops', false),
            self::FEATURE,
            'deleting one of its values',
            $this->features->productShops(null, $idValue)
        );

        $report = [
            'id_feature_value' => $idValue,
            'id_feature' => $value['id_feature'],
            'translations' => $this->features->valueTexts([$idValue])[$idValue] ?? [],
            'products_losing_it' => $this->features->productsCount(null, $idValue),
            'products_sample' => $this->features->productsSample(null, $idValue, $ctx->idShop, $ctx->idLang, self::SAMPLE),
            'catalog_price_rules_left_without_effect' => $this->features->priceRulesOn([$idValue]),
            'other_shops' => $this->scope->describe($others),
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report;
        }
        $this->service->deleteValue($idValue);
        $this->log(sprintf('Feature value %d deleted', $idValue), $ctx, ['id_feature_value' => $idValue]);

        return $report + ['deleted' => true];
    }

    /**
     * @return array{id_feature: int, position: int}
     */
    private function loadFeature(int $idFeature, AuthContext $ctx): array
    {
        $feature = $this->features->feature($idFeature);
        if (null === $feature) {
            throw new NotFoundException(sprintf('No feature #%d.', $idFeature), self::FEATURE_HINT);
        }
        $this->scope->assertOnShop('feature', $idFeature, $ctx, self::FEATURE, self::FEATURE_HINT);

        return $feature;
    }

    /**
     * @return array{id_feature_value: int, id_feature: int, custom: bool, position: int}
     */
    private function loadValue(int $idValue, AuthContext $ctx): array
    {
        $value = $this->features->value($idValue);
        if (null === $value) {
            throw new NotFoundException(sprintf('No feature value #%d.', $idValue), self::VALUE_HINT);
        }
        if ($value['custom']) {
            throw new InvalidArgumentsException(
                sprintf('Feature value #%d is a custom value of a single product.', $idValue),
                'Change or remove it on the product with catalog_set_product_features.'
            );
        }
        $this->scope->assertOnShop('feature', $value['id_feature'], $ctx, self::FEATURE, self::FEATURE_HINT);

        return $value;
    }

    /**
     * @param array<string, int> $ids
     */
    private function log(string $message, AuthContext $ctx, array $ids): void
    {
        $this->logger->info($message, ['id_shop' => $ctx->idShop, 'id_employee' => (int) $ctx->employee->id] + $ids);
    }
}
