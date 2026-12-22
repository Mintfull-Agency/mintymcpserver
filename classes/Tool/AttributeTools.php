<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\CatalogStructure\AttributeRepository;
use Mintfull\MintyMcpServer\CatalogStructure\AttributeService;
use Mintfull\MintyMcpServer\CatalogStructure\RemoteImage;
use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\CatalogStructure\TextInput;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\PrettyBlocks\MediaImporter;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * Attributes (combination options such as Size or Color): groups and their values, with
 * their texts per language, colours, textures and positions.
 */
final class AttributeTools implements ToolProviderInterface
{
    public const GROUP_TYPES = ['select', 'radio', 'color'];
    private const SAMPLE = 20;
    private const GROUP = 'attribute group';
    private const VALUE = 'attribute value';
    private const GROUP_HINT = 'Find the group with attribute_groups_list.';
    private const VALUE_HINT = 'Find the value with attribute_group_get.';
    private const SHARED = 'Names, type and positions are shared by every shop of a group or value: a change on one that other shops also have '
        . 'is refused unless all_shops is true (tell the user which shops first), and your account must manage each of those shops.';

    public function __construct(
        private readonly AttributeRepository $attributes,
        private readonly AttributeService $service,
        private readonly ShopScope $scope,
        private readonly TextInput $texts,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        $attributes = new AttributeRepository($db);

        return new self(
            $attributes,
            new AttributeService($db, $attributes, new RemoteImage(new MediaImporter())),
            new ShopScope(new ShopLinks($db)),
            new TextInput(new LanguageResolver()),
            $logger
        );
    }

    public function getTools(): array
    {
        $language = Schema::language();
        $allShops = Schema::boolean('Allow the change on a group or value other shops also have (ask the user first).');

        return [
            new ToolDefinition(
                'attribute_groups_list',
                'Attributes: list groups',
                'Attribute groups of this shop (the options of combinations: Size, Color...), in their order, with their type and number of values. '
                . 'Read one with attribute_group_get to see its values.',
                ['query' => Schema::string('Filter on the name or the public name.'), 'language' => $language],
                [],
                Capability::ATTRIBUTES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->listGroups($args, $ctx)
            ),
            new ToolDefinition(
                'attribute_group_get',
                'Attributes: read a group',
                'An attribute group with its name and public name in every language, its type, the shops it is on, and its values in their order '
                . '(name in every language, colour and texture for a colour group).',
                ['attribute_group_id' => Schema::id('Group id (see attribute_groups_list).'), 'language' => $language] + Schema::pagination(100, 500),
                ['attribute_group_id'],
                Capability::ATTRIBUTES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->getGroup($args, $ctx)
            ),
            new ToolDefinition(
                'attribute_group_create',
                'Attributes: create a group',
                'Create an attribute group on this shop (or on every shop with all_shops). A plain-string name fills every language; '
                . 'an object keyed by ISO code sets each language. Ask the user to confirm the name and type first.',
                [
                    'name' => Schema::translatable('Name in the back office, e.g. "Shoe size".'),
                    'public_name' => Schema::translatable('Name shown to customers, e.g. "Size". Defaults to the name.'),
                    'group_type' => Schema::enum(self::GROUP_TYPES, 'select (drop-down, default), radio (buttons) or color (swatches).'),
                    'position' => Schema::integer('1-based place among the groups of this shop. Last when omitted.', 1),
                    'all_shops' => Schema::boolean('Create it on every shop (your account must manage them all).'),
                ],
                ['name'],
                Capability::ATTRIBUTES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createGroup($args, $ctx),
                readOnly: false,
                idempotent: false
            ),
            new ToolDefinition(
                'attribute_group_update',
                'Attributes: edit a group',
                'Rename an attribute group (name, public name), change its type or its place. Only the fields given change; a plain-string text '
                . 'changes the language given in "language". ' . self::SHARED,
                [
                    'attribute_group_id' => Schema::id('Group id.'),
                    'name' => Schema::translatable('Name in the back office.'),
                    'public_name' => Schema::translatable('Name shown to customers.'),
                    'group_type' => Schema::enum(self::GROUP_TYPES, 'select, radio or color.'),
                    'position' => Schema::integer('1-based place among the groups of this shop.', 1),
                    'language' => Schema::string('Language ISO code of plain-string texts. Defaults to the shop default language.'),
                    'all_shops' => $allShops,
                ],
                ['attribute_group_id'],
                Capability::ATTRIBUTES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateGroup($args, $ctx),
                readOnly: false
            ),
            new ToolDefinition(
                'attribute_group_delete',
                'Attributes: delete a group',
                'Delete an attribute group with all its values. The combinations made only of its values are deleted, the others lose a value. '
                . 'Always run it first with dry_run true, tell the user how many combinations and products it touches, and wait for their go. '
                . 'Cannot be undone. A group other shops also have, or whose values products of other shops use, is deleted there too: refused unless all_shops is true.',
                [
                    'attribute_group_id' => Schema::id('Group id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.', true),
                    'all_shops' => $allShops,
                ],
                ['attribute_group_id'],
                Capability::ATTRIBUTES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->deleteGroup($args, $ctx),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
            new ToolDefinition(
                'attribute_value_create',
                'Attributes: create a value',
                'Add a value to an attribute group on this shop (or on every shop of the group with all_shops). A plain-string name fills every language. '
                . 'Colour groups take a hex colour or a texture image (public https URL). Returns the existing value when the group already has one of that name.',
                [
                    'attribute_group_id' => Schema::id('Group id.'),
                    'name' => Schema::translatable('Value, e.g. "XL" or "Navy blue".'),
                    'color' => Schema::string('Colour groups: hex colour, e.g. "#1B2A4A".'),
                    'texture_url' => Schema::string('Colour groups: public https URL of a texture image (JPG, PNG, GIF, WebP), shown instead of the colour.'),
                    'position' => Schema::integer('1-based place among the values of the group on this shop. Last when omitted.', 1),
                    'all_shops' => Schema::boolean('Add it on every shop of the group (your account must manage them all).'),
                ],
                ['attribute_group_id', 'name'],
                Capability::ATTRIBUTES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->createValue($args, $ctx),
                readOnly: false,
                openWorld: true
            ),
            new ToolDefinition(
                'attribute_value_update',
                'Attributes: edit a value',
                'Rename an attribute value, change its colour or texture, or its place. Only the fields given change; a plain-string name changes '
                . 'the language given in "language". ' . self::SHARED,
                [
                    'attribute_value_id' => Schema::id('Value id (see attribute_group_get).'),
                    'name' => Schema::translatable('Value.'),
                    'color' => Schema::string('Colour groups: hex colour, e.g. "#1B2A4A".'),
                    'texture_url' => Schema::string('Colour groups: public https URL of a new texture image.'),
                    'remove_texture' => Schema::boolean('Colour groups: remove the texture image (the colour shows again).'),
                    'position' => Schema::integer('1-based place among the values of the group on this shop.', 1),
                    'language' => Schema::string('Language ISO code of a plain-string name. Defaults to the shop default language.'),
                    'all_shops' => $allShops,
                ],
                ['attribute_value_id'],
                Capability::ATTRIBUTES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->updateValue($args, $ctx),
                readOnly: false,
                openWorld: true
            ),
            new ToolDefinition(
                'attribute_value_delete',
                'Attributes: delete a value',
                'Delete an attribute value. Every combination holding it is deleted (a product then gets another default combination). '
                . 'Always run it first with dry_run true, tell the user how many combinations and products it touches and which vouchers lose '
                . 'their condition on it, and wait for their go. Cannot be undone. A value other shops also have, or that products or vouchers of '
                . 'other shops use, is deleted there too: refused unless all_shops is true.',
                [
                    'attribute_value_id' => Schema::id('Value id.'),
                    'dry_run' => Schema::boolean('true (default): report only, nothing is deleted.', true),
                    'all_shops' => $allShops,
                ],
                ['attribute_value_id'],
                Capability::ATTRIBUTES_DELETE,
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
    private function listGroups(Args $args, AuthContext $ctx): array
    {
        $idLang = $this->texts->idLang($args, $ctx);
        $groups = $this->attributes->groups($ctx->idShop, $idLang, $args->string('query', null, 128));

        return ['attribute_groups' => $groups, 'count' => count($groups), 'language' => $this->texts->isoCode($idLang, $ctx)];
    }

    /**
     * @return array<string, mixed>
     */
    private function getGroup(Args $args, AuthContext $ctx): array
    {
        $idGroup = $args->requireInt('attribute_group_id', 1);
        $idLang = $this->texts->idLang($args, $ctx);
        $group = $this->loadGroup($idGroup, $ctx);
        $values = $this->attributes->values($idGroup, $ctx->idShop, $idLang, $args->limit(100, 500), $args->offset());
        $texts = $this->attributes->valueTexts(array_map(static fn (array $value): int => $value['id_attribute'], $values));
        $isColor = 'color' === $group['group_type'];
        foreach ($values as $i => $value) {
            $values[$i]['translations'] = $texts[$value['id_attribute']] ?? [];
            if ($isColor) {
                $values[$i]['texture_url'] = $this->service->textureUrl($value['id_attribute']);
            } else {
                unset($values[$i]['color']);
            }
        }

        return [
            'attribute_group' => [
                'id_attribute_group' => $idGroup,
                'group_type' => $group['group_type'],
                'position' => $group['position'] + 1,
                'translations' => $this->attributes->groupTexts($idGroup),
                'shops' => $this->scope->describe($this->scope->links()->shopsOf('attribute_group', $idGroup)),
            ],
            'values' => $values,
            'values_total' => $this->attributes->valuesCount($idGroup, $ctx->idShop),
            'language' => $this->texts->isoCode($idLang, $ctx),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function createGroup(Args $args, AuthContext $ctx): array
    {
        $type = (string) $args->enum('group_type', self::GROUP_TYPES, 'select');
        $names = (array) $this->texts->forCreation($args, 'name', $ctx, 128);
        $publicNames = $this->texts->forCreation($args, 'public_name', $ctx, 64) ?? $names;
        $position = $args->int('position', null, 1);
        $shops = $this->scope->creationShops($ctx, (bool) $args->bool('all_shops', false), self::GROUP);

        $idGroup = $this->service->createGroup($names, $publicNames, $type, $shops);
        if (null !== $position) {
            $this->service->moveGroup($idGroup, $ctx->idShop, $position);
        }
        $this->log(sprintf('Attribute group %d created on shops %s', $idGroup, implode(',', $shops)), $ctx, ['id_attribute_group' => $idGroup]);

        return ['created' => true, 'id_attribute_group' => $idGroup, 'shops' => $this->scope->describe($shops)];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateGroup(Args $args, AuthContext $ctx): array
    {
        $idGroup = $args->requireInt('attribute_group_id', 1);
        $idLang = $this->texts->idLang($args, $ctx);
        $group = $this->loadGroup($idGroup, $ctx);
        $names = $this->texts->forUpdate($args, 'name', $ctx, $idLang, 128);
        $publicNames = $this->texts->forUpdate($args, 'public_name', $ctx, $idLang, 64);
        $type = $args->enum('group_type', self::GROUP_TYPES);
        $position = $args->int('position', null, 1);
        if (null === $names && null === $publicNames && null === $type && null === $position) {
            throw new InvalidArgumentsException('Nothing to change: give name, public_name, group_type or position.');
        }
        $others = $this->scope->guardShared('attribute_group', $idGroup, $ctx, (bool) $args->bool('all_shops', false), self::GROUP, 'changing it');

        $before = $this->attributes->groupTexts($idGroup);
        if (null !== $names || null !== $publicNames || null !== $type) {
            $this->service->updateGroup($idGroup, $ctx->idShop, $names, $publicNames, $type);
        }
        if (null !== $position) {
            $this->service->moveGroup($idGroup, $ctx->idShop, $position);
        }
        $this->log(sprintf('Attribute group %d updated', $idGroup), $ctx, ['id_attribute_group' => $idGroup]);

        return [
            'updated' => true,
            'id_attribute_group' => $idGroup,
            'previous' => ['group_type' => $group['group_type'], 'translations' => $before],
            'translations' => $this->attributes->groupTexts($idGroup),
            'other_shops' => $this->scope->describe($others),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteGroup(Args $args, AuthContext $ctx): array
    {
        $idGroup = $args->requireInt('attribute_group_id', 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $this->loadGroup($idGroup, $ctx);
        $valueIds = $this->attributes->valueIds($idGroup);
        // The values and combinations go on every shop (AllShopsContext): the shops of those combinations count too.
        $others = $this->scope->guardShared(
            'attribute_group',
            $idGroup,
            $ctx,
            (bool) $args->bool('all_shops', false),
            self::GROUP,
            'deleting it',
            $this->attributes->combinationShops($valueIds)
        );

        $report = [
            'id_attribute_group' => $idGroup,
            'translations' => $this->attributes->groupTexts($idGroup),
            'values_deleted' => count($valueIds),
            'impact_all_shops' => $this->attributes->combinationImpact($valueIds),
            'products_sample' => $this->attributes->productsUsing($valueIds, $ctx->idShop, $ctx->idLang, self::SAMPLE),
            'catalog_price_rules_left_without_effect' => $this->attributes->priceRulesOn($valueIds),
            'other_shops' => $this->scope->describe($others),
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report;
        }
        $this->service->deleteGroup($idGroup, $ctx->idShop, array_merge([$ctx->idShop], $others));
        $this->log(sprintf('Attribute group %d deleted with %d values', $idGroup, count($valueIds)), $ctx, ['id_attribute_group' => $idGroup]);

        return $report + ['deleted' => true];
    }

    /**
     * @return array<string, mixed>
     */
    private function createValue(Args $args, AuthContext $ctx): array
    {
        $idGroup = $args->requireInt('attribute_group_id', 1);
        $group = $this->loadGroup($idGroup, $ctx);
        $names = (array) $this->texts->forCreation($args, 'name', $ctx, 128);
        [$color, $texture] = $this->colorArguments($args, $group['group_type']);
        $position = $args->int('position', null, 1);
        $existing = $this->attributes->valueNameTaken($idGroup, (string) ($names[$ctx->idLang] ?? reset($names)), $ctx->idLang);
        if (null !== $existing) {
            return [
                'created' => false,
                'id_attribute' => $existing,
                'on_this_shop' => $this->scope->links()->isOnShop('attribute', $existing, $ctx->idShop),
                'note' => 'The group already has a value of that name: it was not created again.',
            ];
        }
        $groupShops = $this->scope->links()->shopsOf('attribute_group', $idGroup);
        $shops = (bool) $args->bool('all_shops', false) ? $groupShops : [$ctx->idShop];
        ShopAuthority::assertManagesAll($shops, $ctx->employee, self::VALUE);
        if (null !== $texture) {
            RemoteImage::assertHttpsUrl($texture, 'texture_url');
        }

        $idAttribute = $this->service->createValue($idGroup, $names, $color, $shops);
        $result = ['created' => true, 'id_attribute' => $idAttribute, 'shops' => $this->scope->describe($shops)];
        if (null !== $position) {
            $this->service->moveValue($idAttribute, $idGroup, $ctx->idShop, $position);
        }
        if (null !== $texture) {
            $result += $this->textureStep(fn () => $this->service->setTexture($idAttribute, $texture, $ctx->idShop), $idAttribute, $ctx);
        }
        $this->log(sprintf('Attribute value %d created in group %d', $idAttribute, $idGroup), $ctx, ['id_attribute' => $idAttribute]);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function updateValue(Args $args, AuthContext $ctx): array
    {
        $idAttribute = $args->requireInt('attribute_value_id', 1);
        $idLang = $this->texts->idLang($args, $ctx);
        $value = $this->loadValue($idAttribute, $ctx);
        $group = $this->attributes->group($value['id_attribute_group']);
        $names = $this->texts->forUpdate($args, 'name', $ctx, $idLang, 128);
        [$color, $texture] = $this->colorArguments($args, (string) ($group['group_type'] ?? ''));
        $removeTexture = (bool) $args->bool('remove_texture', false);
        $position = $args->int('position', null, 1);
        if (null === $names && null === $color && null === $texture && !$removeTexture && null === $position) {
            throw new InvalidArgumentsException('Nothing to change: give name, color, texture_url, remove_texture or position.');
        }
        if (null !== $texture && $removeTexture) {
            throw new InvalidArgumentsException('Give texture_url or remove_texture, not both.');
        }
        if (null !== $names) {
            foreach ($names as $lang => $name) {
                $taken = $this->attributes->valueNameTaken($value['id_attribute_group'], $name, (int) $lang, $idAttribute);
                if (null !== $taken) {
                    throw new InvalidArgumentsException(sprintf('Value #%d of this group already has the name "%s".', $taken, $name), 'Pick another name, or delete the duplicate first.');
                }
            }
        }
        if (null !== $texture) {
            RemoteImage::assertHttpsUrl($texture, 'texture_url');
        }
        $others = $this->scope->guardShared('attribute', $idAttribute, $ctx, (bool) $args->bool('all_shops', false), self::VALUE, 'changing it');

        $before = $this->attributes->valueTexts([$idAttribute])[$idAttribute] ?? [];
        if (null !== $names || null !== $color) {
            $this->service->updateValue($idAttribute, $ctx->idShop, $names, $color);
        }
        if (null !== $position) {
            $this->service->moveValue($idAttribute, $value['id_attribute_group'], $ctx->idShop, $position);
        }
        $result = [
            'updated' => true,
            'id_attribute' => $idAttribute,
            'previous' => ['color' => $value['color'], 'translations' => $before],
            'translations' => $this->attributes->valueTexts([$idAttribute])[$idAttribute] ?? [],
            'other_shops' => $this->scope->describe($others),
        ];
        if ($removeTexture) {
            $this->service->deleteTexture($idAttribute);
            $result['texture_url'] = null;
        }
        if (null !== $texture) {
            $result += $this->textureStep(fn () => $this->service->setTexture($idAttribute, $texture, $ctx->idShop), $idAttribute, $ctx);
        }
        $this->log(sprintf('Attribute value %d updated', $idAttribute), $ctx, ['id_attribute' => $idAttribute]);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function deleteValue(Args $args, AuthContext $ctx): array
    {
        $idAttribute = $args->requireInt('attribute_value_id', 1);
        $dryRun = (bool) $args->bool('dry_run', true);
        $value = $this->loadValue($idAttribute, $ctx);
        // The core delete also strips the value from the product restrictions of every voucher,
        // whatever its shops (CartRule::cleanProductRuleIntegrity): their shops must be managed too.
        $cartRules = $this->attributes->cartRulesOn([$idAttribute], $ctx->idLang);
        $productShops = $this->attributes->combinationShops([$idAttribute]);
        $voucherShops = ShopScope::cartRuleShops($cartRules);
        $others = $this->scope->guardShared(
            'attribute',
            $idAttribute,
            $ctx,
            (bool) $args->bool('all_shops', false),
            self::VALUE,
            'deleting it',
            array_merge($productShops, $voucherShops),
            match (true) {
                [] === array_diff($voucherShops, $productShops) => 'products',
                [] === array_diff($productShops, $voucherShops) => 'vouchers',
                default => 'products or vouchers',
            }
        );
        $impact = $this->attributes->combinationImpact([$idAttribute]);

        $report = [
            'id_attribute' => $idAttribute,
            'id_attribute_group' => $value['id_attribute_group'],
            'translations' => $this->attributes->valueTexts([$idAttribute])[$idAttribute] ?? [],
            // ProductAttribute::delete() deletes every combination holding the value, whatever its other values.
            'impact_all_shops' => [
                'combinations_deleted' => $impact['combinations_deleted'] + $impact['combinations_changed'],
                'products' => $impact['products'],
            ],
            'products_sample' => $this->attributes->productsUsing([$idAttribute], $ctx->idShop, $ctx->idLang, self::SAMPLE),
            'catalog_price_rules_left_without_effect' => $this->attributes->priceRulesOn([$idAttribute]),
            'cart_rules_losing_product_restriction' => $this->scope->describeCartRules($cartRules),
            'other_shops' => $this->scope->describe($others),
            'dry_run' => $dryRun,
        ];
        if ($dryRun) {
            return $report;
        }
        $this->service->deleteValue($idAttribute, $ctx->idShop, array_merge([$ctx->idShop], $others));
        $this->log(sprintf('Attribute value %d deleted', $idAttribute), $ctx, ['id_attribute' => $idAttribute]);

        return $report + ['deleted' => true];
    }

    /**
     * @return array{id_attribute_group: int, group_type: string, position: int}
     */
    private function loadGroup(int $idGroup, AuthContext $ctx): array
    {
        $group = $this->attributes->group($idGroup);
        if (null === $group) {
            throw new NotFoundException(sprintf('No attribute group #%d.', $idGroup), self::GROUP_HINT);
        }
        $this->scope->assertOnShop('attribute_group', $idGroup, $ctx, self::GROUP, self::GROUP_HINT);

        return $group;
    }

    /**
     * @return array{id_attribute: int, id_attribute_group: int, color: string, position: int}
     */
    private function loadValue(int $idAttribute, AuthContext $ctx): array
    {
        $value = $this->attributes->value($idAttribute);
        if (null === $value) {
            throw new NotFoundException(sprintf('No attribute value #%d.', $idAttribute), self::VALUE_HINT);
        }
        $this->scope->assertOnShop('attribute', $idAttribute, $ctx, self::VALUE, self::VALUE_HINT);

        return $value;
    }

    /**
     * @return array{string|null, string|null} colour and texture URL
     */
    private function colorArguments(Args $args, string $groupType): array
    {
        $color = $args->string('color', null, 32);
        $texture = $args->string('texture_url', null, 2048);
        $removeTexture = (bool) $args->bool('remove_texture', false);
        if ((null !== $color || null !== $texture || $removeTexture) && 'color' !== $groupType) {
            throw new InvalidArgumentsException(
                'Only the values of a colour group (group_type "color") have a colour or a texture.',
                'Leave out color, texture_url and remove_texture, or change the group type to color first.'
            );
        }
        if (null !== $color) {
            $color = trim($color);
            if (1 !== preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $color)) {
                throw new InvalidArgumentsException('color must be a hex colour such as "#1B2A4A".', null, ['color' => 'hex colour expected']);
            }
        }

        return [$color, null === $texture ? null : trim($texture)];
    }

    /**
     * The texture comes after the value is saved: a failure there leaves the saved value and says so.
     *
     * @return array<string, mixed>
     */
    private function textureStep(callable $store, int $idAttribute, AuthContext $ctx): array
    {
        try {
            $store();
        } catch (\Throwable $e) {
            $this->logger->warning('Attribute texture not saved: ' . $e->getMessage(), ['id_attribute' => $idAttribute, 'id_shop' => $ctx->idShop]);

            $reason = $e instanceof ToolException ? ' ' . $e->getMessage() : '';

            return ['warnings' => ['The value was saved, but its texture image was not.' . $reason . ' Retry with attribute_value_update, or add it in the back office.']];
        }

        return ['texture_url' => $this->service->textureUrl($idAttribute)];
    }

    /**
     * @param array<string, int> $ids
     */
    private function log(string $message, AuthContext $ctx, array $ids): void
    {
        $this->logger->info($message, ['id_shop' => $ctx->idShop, 'id_employee' => (int) $ctx->employee->id] + $ids);
    }
}
