<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\AttributeRepository;
use Mintfull\MintyMcpServer\CatalogStructure\AttributeService;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Tool\AttributeTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class AttributeToolsTest extends CatalogStructureTestCase
{
    private AttributeRepository&MockObject $attributes;
    private AttributeService&MockObject $service;
    private AttributeTools $tools;

    protected function setUp(): void
    {
        parent::setUp();
        $this->attributes = $this->createMock(AttributeRepository::class);
        $this->service = $this->createMock(AttributeService::class);
        $this->tools = new AttributeTools($this->attributes, $this->service, $this->scope(), $this->texts(), $this->createStub(ModuleLogger::class));
        $this->attributes->method('group')->willReturnCallback(
            static fn (int $id): ?array => match ($id) {
                3 => ['id_attribute_group' => 3, 'group_type' => 'select', 'position' => 0],
                4 => ['id_attribute_group' => 4, 'group_type' => 'color', 'position' => 1],
                default => null,
            }
        );
        $this->attributes->method('value')->willReturnCallback(
            static fn (int $id): ?array => 25 === $id ? ['id_attribute' => 25, 'id_attribute_group' => 4, 'color' => '#000000', 'position' => 0] : null
        );
    }

    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(): void
    {
        $this->assertToolContracts($this->tools, [
            'attribute_groups_list' => [Capability::ATTRIBUTES_READ, true, false, true],
            'attribute_group_get' => [Capability::ATTRIBUTES_READ, true, false, true],
            'attribute_group_create' => [Capability::ATTRIBUTES_CREATE, false, false, false],
            'attribute_group_update' => [Capability::ATTRIBUTES_UPDATE, false, false, true],
            'attribute_group_delete' => [Capability::ATTRIBUTES_DELETE, false, true, false],
            'attribute_value_create' => [Capability::ATTRIBUTES_CREATE, false, false, true],
            'attribute_value_update' => [Capability::ATTRIBUTES_UPDATE, false, false, true],
            'attribute_value_delete' => [Capability::ATTRIBUTES_DELETE, false, true, false],
        ]);
    }

    public function testGetGroup_GroupOfAnotherShop_IsNotFound(): void
    {
        $this->shops['attribute_group:3'] = [2];

        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No attribute group #3 on this shop.');

        $this->call($this->tools, 'attribute_group_get', ['attribute_group_id' => 3]);
    }

    public function testGetGroup_SelectGroup_HidesTheColourAndGivesTheTranslations(): void
    {
        $this->attributes->method('values')->willReturn([['id_attribute' => 10, 'name' => 'S', 'color' => '', 'position' => 1]]);
        $this->attributes->method('valueTexts')->willReturn([10 => ['fr' => ['name' => 'S'], 'en' => ['name' => 'S']]]);
        $this->service->expects(self::never())->method('textureUrl');

        $result = $this->call($this->tools, 'attribute_group_get', ['attribute_group_id' => 3]);

        self::assertArrayNotHasKey('color', $result['values'][0]);
        self::assertSame(['fr' => ['name' => 'S'], 'en' => ['name' => 'S']], $result['values'][0]['translations']);
        self::assertSame(1, $result['attribute_group']['position']);
    }

    public function testCreateGroup_PlainName_FillsEveryLanguageAndStaysOnThisShop(): void
    {
        $this->service->expects(self::once())->method('createGroup')
            ->with([1 => 'Pointure', 2 => 'Pointure'], [1 => 'Pointure', 2 => 'Pointure'], 'select', [1])
            ->willReturn(7);
        $this->service->expects(self::never())->method('moveGroup');

        $result = $this->call($this->tools, 'attribute_group_create', ['name' => 'Pointure']);

        self::assertSame(7, $result['id_attribute_group']);
        self::assertSame([['id_shop' => 1, 'name' => 'Main']], $result['shops']);
    }

    public function testCreateGroup_ObjectName_FillsTheMissingLanguagesFromTheDefaultOne(): void
    {
        $this->service->expects(self::once())->method('createGroup')
            ->with([1 => 'Taille', 2 => 'Taille'], [1 => 'Taille', 2 => 'Size'], 'radio', [1, 2])
            ->willReturn(8);

        $this->call($this->tools, 'attribute_group_create', [
            'name' => ['fr' => 'Taille'],
            'public_name' => ['fr' => 'Taille', 'en' => 'Size'],
            'group_type' => 'radio',
            'all_shops' => true,
        ]);
    }

    public function testCreateGroup_UnknownLanguage_IsRefused(): void
    {
        $this->service->expects(self::never())->method('createGroup');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Unknown or inactive language "de"');

        $this->call($this->tools, 'attribute_group_create', ['name' => ['de' => 'Größe']]);
    }

    public function testCreateGroup_AllShopsWithoutAuthorityOnEachShop_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->service->expects(self::never())->method('createGroup');

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'attribute_group_create', ['name' => 'Taille', 'all_shops' => true]);
    }

    public function testUpdateGroup_SharedGroupWithoutAllShops_NamesTheOtherShops(): void
    {
        $this->shops['attribute_group:3'] = [1, 2];
        $this->service->expects(self::never())->method('updateGroup');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('The attribute group #3 is also on Outlet (2): changing it changes it there too.');

        $this->call($this->tools, 'attribute_group_update', ['attribute_group_id' => 3, 'name' => 'Taille']);
    }

    public function testUpdateGroup_SharedGroupWithAllShops_UpdatesTheLanguageGiven(): void
    {
        $this->shops['attribute_group:3'] = [1, 2];
        $this->service->expects(self::once())->method('updateGroup')->with(3, 1, [2 => 'Size'], null, null);

        $result = $this->call($this->tools, 'attribute_group_update', ['attribute_group_id' => 3, 'name' => 'Size', 'language' => 'en', 'all_shops' => true]);

        self::assertTrue($result['updated']);
        self::assertSame([['id_shop' => 2, 'name' => 'Outlet']], $result['other_shops']);
    }

    public function testUpdateGroup_NothingToChange_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Nothing to change');

        $this->call($this->tools, 'attribute_group_update', ['attribute_group_id' => 3]);
    }

    public function testDeleteGroup_DefaultsToDryRun_AndCountsTheCombinations(): void
    {
        $this->attributes->method('valueIds')->willReturn([10, 11]);
        $this->attributes->method('combinationImpact')->with([10, 11])->willReturn(['combinations_deleted' => 4, 'combinations_changed' => 2, 'products' => 3]);
        $this->attributes->method('priceRulesOn')->willReturn([9]);
        $this->service->expects(self::never())->method('deleteGroup');

        $result = $this->call($this->tools, 'attribute_group_delete', ['attribute_group_id' => 3]);

        self::assertTrue($result['dry_run']);
        self::assertSame(2, $result['values_deleted']);
        self::assertSame(['combinations_deleted' => 4, 'combinations_changed' => 2, 'products' => 3], $result['impact_all_shops']);
        self::assertSame([9], $result['catalog_price_rules_left_without_effect']);
        self::assertArrayNotHasKey('deleted', $result);
    }

    public function testDeleteGroup_Confirmed_DeletesOnEveryShopOfTheGroup(): void
    {
        $this->shops['attribute_group:3'] = [1, 2];
        $this->attributes->method('valueIds')->willReturn([]);
        $this->attributes->method('combinationImpact')->willReturn(['combinations_deleted' => 0, 'combinations_changed' => 0, 'products' => 0]);
        $this->service->expects(self::once())->method('deleteGroup')->with(3, 1, [1, 2]);

        $result = $this->call($this->tools, 'attribute_group_delete', ['attribute_group_id' => 3, 'dry_run' => false, 'all_shops' => true]);

        self::assertTrue($result['deleted']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidColours')]
    public function testCreateValue_InvalidColourArguments_AreRefused(array $arguments, string $message): void
    {
        $this->service->expects(self::never())->method('createValue');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->call($this->tools, 'attribute_value_create', $arguments + ['name' => 'Bleu']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidColours(): array
    {
        return [
            'colour on a select group' => [['attribute_group_id' => 3, 'color' => '#000000'], 'Only the values of a colour group'],
            'texture on a select group' => [['attribute_group_id' => 3, 'texture_url' => 'https://example.com/t.jpg'], 'Only the values of a colour group'],
            'colour name' => [['attribute_group_id' => 4, 'color' => 'blue'], 'hex colour'],
            'texture over http' => [['attribute_group_id' => 4, 'texture_url' => 'http://example.com/t.jpg'], 'absolute https URL'],
        ];
    }

    public function testCreateValue_ExistingName_ReturnsTheExistingValue(): void
    {
        $this->attributes->method('valueNameTaken')->willReturn(25);
        $this->service->expects(self::never())->method('createValue');

        $result = $this->call($this->tools, 'attribute_value_create', ['attribute_group_id' => 4, 'name' => 'Noir']);

        self::assertFalse($result['created']);
        self::assertSame(25, $result['id_attribute']);
    }

    public function testCreateValue_TextureFails_KeepsTheValueAndWarns(): void
    {
        $this->service->method('createValue')->willReturn(30);
        $this->service->method('setTexture')->willThrowException(new \RuntimeException('disk full at /var/www'));

        $result = $this->call($this->tools, 'attribute_value_create', [
            'attribute_group_id' => 4,
            'name' => 'Marine',
            'color' => '#1B2A4A',
            'texture_url' => 'https://example.com/marine.jpg',
        ]);

        self::assertTrue($result['created']);
        self::assertStringContainsString('its texture image was not', $result['warnings'][0]);
        self::assertStringNotContainsString('/var/www', $result['warnings'][0]);
    }

    public function testUpdateValue_TextureAndRemoveTexture_AreRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('not both');

        $this->call($this->tools, 'attribute_value_update', ['attribute_value_id' => 25, 'texture_url' => 'https://example.com/a.jpg', 'remove_texture' => true]);
    }

    public function testUpdateValue_NameOfAnotherValue_IsRefused(): void
    {
        $this->attributes->method('valueNameTaken')->willReturn(26);
        $this->service->expects(self::never())->method('updateValue');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Value #26 of this group already has the name "Blanc".');

        $this->call($this->tools, 'attribute_value_update', ['attribute_value_id' => 25, 'name' => 'Blanc']);
    }

    public function testDeleteValue_DryRun_CountsEveryCombinationHoldingIt(): void
    {
        $this->attributes->method('combinationImpact')->with([25])->willReturn(['combinations_deleted' => 1, 'combinations_changed' => 5, 'products' => 2]);
        $this->service->expects(self::never())->method('deleteValue');

        $result = $this->call($this->tools, 'attribute_value_delete', ['attribute_value_id' => 25]);

        self::assertSame(['combinations_deleted' => 6, 'products' => 2], $result['impact_all_shops']);
        self::assertTrue($result['dry_run']);
    }

    public function testDeleteValue_UnknownValue_IsNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->call($this->tools, 'attribute_value_delete', ['attribute_value_id' => 99, 'dry_run' => false]);
    }

    public function testDeleteValue_UsedByProductsOfAnotherShop_IsAConflictBeforeAnyDeletion(): void
    {
        // The value is only on shop 1, but a product of shop 2 has a combination holding it.
        $this->shops['attribute:25'] = [1];
        $this->attributes->method('combinationShops')->with([25])->willReturn([1, 2]);
        $this->service->expects(self::never())->method('deleteValue');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('is used by products of Outlet (2)');

        $this->call($this->tools, 'attribute_value_delete', ['attribute_value_id' => 25, 'dry_run' => false]);
    }

    public function testDeleteValue_VoucherOfAShopTheEmployeeCannotManage_IsForbidden(): void
    {
        // The value and its combinations are only on shop 1, but a voucher of shop 2 is restricted to it.
        \Shop::$multistore = true;
        $this->attributes->method('combinationShops')->willReturn([1]);
        $this->attributes->method('cartRulesOn')->with([25], 1)->willReturn([['id_cart_rule' => 40, 'name' => 'Red -10%', 'shops' => [2]]]);
        $this->service->expects(self::never())->method('deleteValue');

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'attribute_value_delete', ['attribute_value_id' => 25, 'dry_run' => false, 'all_shops' => true]);
    }

    public function testDeleteValue_VoucherOfAnotherShop_IsAConflictNamingTheVouchers(): void
    {
        $this->attributes->method('combinationShops')->willReturn([1]);
        $this->attributes->method('cartRulesOn')->willReturn([['id_cart_rule' => 40, 'name' => 'Red -10%', 'shops' => [1, 2]]]);
        $this->service->expects(self::never())->method('deleteValue');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('is used by vouchers of Outlet (2)');

        $this->call($this->tools, 'attribute_value_delete', ['attribute_value_id' => 25], true);
    }

    public function testDeleteValue_DryRunWithVouchers_ListsThemWithTheirShops(): void
    {
        $this->attributes->method('combinationShops')->willReturn([1]);
        $this->attributes->method('combinationImpact')->willReturn(['combinations_deleted' => 0, 'combinations_changed' => 0, 'products' => 0]);
        $this->attributes->method('cartRulesOn')->willReturn([['id_cart_rule' => 40, 'name' => 'Red -10%', 'shops' => [1, 2]]]);

        $result = $this->call($this->tools, 'attribute_value_delete', ['attribute_value_id' => 25, 'all_shops' => true], true);

        self::assertSame(
            [['id_cart_rule' => 40, 'name' => 'Red -10%', 'shops' => [['id_shop' => 1, 'name' => 'Main'], ['id_shop' => 2, 'name' => 'Outlet']]]],
            $result['cart_rules_losing_product_restriction']
        );
        self::assertSame([['id_shop' => 2, 'name' => 'Outlet']], $result['other_shops']);
    }

    public function testDeleteGroup_CombinationsOnAShopTheEmployeeCannotManage_IsForbidden(): void
    {
        \Shop::$multistore = true;
        $this->attributes->method('valueIds')->willReturn([10]);
        $this->attributes->method('combinationShops')->with([10])->willReturn([2]);
        $this->service->expects(self::never())->method('deleteGroup');

        $this->expectException(ForbiddenException::class);

        $this->call($this->tools, 'attribute_group_delete', ['attribute_group_id' => 3, 'dry_run' => false, 'all_shops' => true]);
    }

    public function testCreateValue_ExistingNameOfAnotherShop_SaysItIsNotOnThisShop(): void
    {
        $this->shops['attribute:25'] = [2];
        $this->attributes->method('valueNameTaken')->willReturn(25);

        $result = $this->call($this->tools, 'attribute_value_create', ['attribute_group_id' => 4, 'name' => 'Noir']);

        self::assertFalse($result['created']);
        self::assertFalse($result['on_this_shop']);
    }
}
