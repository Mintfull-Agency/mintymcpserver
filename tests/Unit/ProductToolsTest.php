<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Dto\ProductChanges;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Pricing\GuardedCall;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\ProductService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\ProductTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductToolsTest extends TestCase
{
    private const FULL = [Capability::PRODUCTS_READ, Capability::PRODUCTS_CREATE, Capability::PRODUCTS_UPDATE];

    public function testProductCreate_CreateOnlyProfileSettingStatusOrPrice_IsForbidden(): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::never())->method('create');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage('products.update');

        ($this->tool($service, 'product_create')->handler)(
            new Args(['name' => 'Draft', 'active' => true, 'price_tax_excl' => 0.01]),
            $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_CREATE])
        );
    }

    public function testProductCreate_CreateOnlyProfileWithNameOnly_CreatesWithoutScalarFields(): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::once())
            ->method('create')
            ->with(self::callback(static fn ($changes): bool => [] === $changes->scalarFields && null === $changes->quantity))
            ->willReturn(['id_product' => 9]);

        $result = ($this->tool($service, 'product_create')->handler)(
            new Args(['name' => 'Draft']),
            $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_CREATE])
        );

        self::assertSame(9, $result['id_product']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function updateOnlyArgumentsProvider(): iterable
    {
        yield 'product_type' => [['product_type' => 'virtual']];
        yield 'accessory_ids' => [['accessory_ids' => [45]]];
        yield 'tags' => [['tags' => 'Licence']];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('updateOnlyArgumentsProvider')]
    public function testProductCreate_CreateOnlyProfileWithTypeAccessoriesOrTags_IsForbidden(array $extra): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::never())->method('create');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage((string) array_key_first($extra));

        ($this->tool($service, 'product_create')->handler)(
            new Args(['name' => 'Draft'] + $extra),
            $this->context([Capability::PRODUCTS_READ, Capability::PRODUCTS_CREATE])
        );
    }

    public function testProductCreate_VirtualWithAccessoriesAndTags_PassesThemToTheService(): void
    {
        $changes = $this->capture('product_create', [
            'name' => 'Minty MCP Server',
            'price_tax_excl' => 49.0,
            'product_type' => 'virtual',
            'accessory_ids' => [45, '45', 12],
            'tags' => 'Licence, Module',
        ]);

        self::assertSame('virtual', $changes->productType);
        self::assertSame([45, 12], $changes->accessoryIds);
        // A plain value fills every language on creation, like the texts.
        self::assertSame([1 => ['Licence', 'Module'], 2 => ['Licence', 'Module']], $changes->tags);
    }

    public function testProductUpdate_TagsAsString_OnlyReplaceTheDefaultLanguage(): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, 'tags' => ['Licence']]);

        self::assertSame([1 => ['Licence']], $changes->tags);
        self::assertNull($changes->productType);
        self::assertNull($changes->accessoryIds);
        self::assertFalse($changes->isEmpty());
    }

    public function testProductUpdate_TagsKeyedByLanguage_MapsIsoCodesAndAllowsEmptying(): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, 'tags' => ['fr' => 'Licence', 'en' => []]]);

        self::assertSame([1 => ['Licence'], 2 => []], $changes->tags);
    }

    public function testProductUpdate_EmptyTagString_RemovesTheDefaultLanguageTags(): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, 'tags' => '']);

        self::assertSame([1 => []], $changes->tags);
    }

    public function testProductUpdate_EmptyAccessoryList_RemovesThemAll(): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, 'accessory_ids' => []]);

        self::assertSame([], $changes->accessoryIds);
        self::assertFalse($changes->isEmpty());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidUpdateProvider(): iterable
    {
        yield 'pack type' => [['product_type' => 'pack'], 'product_type'];
        yield 'combinations type' => [['product_type' => 'combinations'], 'product_type'];
        yield 'accessory id zero' => [['accessory_ids' => [0]], 'accessory_ids'];
        yield 'accessories as object' => [['accessory_ids' => ['a' => 1]], 'accessory_ids'];
        yield 'too many accessories' => [['accessory_ids' => range(1, 51)], 'accessory_ids'];
        yield 'tags as boolean' => [['tags' => true], 'tags'];
        yield 'tags as number' => [['tags' => 3], 'tags'];
        yield 'tag too long in a language' => [['tags' => ['fr' => [str_repeat('x', 33)]]], 'tags.fr'];
        yield 'same language twice' => [['tags' => ['fr' => 'A', 'FR' => 'B']], 'twice'];
        // JSON {} decodes to []: it names no language and must not clear the default one (audit run 4).
        yield 'empty tags value' => [['tags' => []], 'names no language'];
        // PrestaShop 8.1+ keeps the MPN to 40 characters, the UPC to 12 and the EAN-13 to 13, not the 64 of the reference.
        yield 'MPN over 40 characters' => [['mpn' => str_repeat('M', 41)], '"mpn" cannot exceed 40'];
        yield 'UPC over 12 characters' => [['upc' => str_repeat('1', 13)], '"upc" cannot exceed 12'];
        yield 'EAN-13 over 13 characters' => [['ean13' => str_repeat('1', 14)], '"ean13" cannot exceed 13'];
        yield 'reference over 64 characters' => [['reference' => str_repeat('R', 65)], '"reference" cannot exceed 64'];
        yield 'ISBN over 32 characters' => [['isbn' => str_repeat('1', 33)], '"isbn" cannot exceed 32'];
        yield 'unit label over 255 characters' => [['unity' => str_repeat('k', 256)], '"unity" cannot exceed 255'];
        yield 'price tax excluded and included' => [['price_tax_excl' => 10, 'price_tax_incl' => 12], 'not both'];
        yield 'negative price tax included' => [['price_tax_incl' => -1], 'price_tax_incl'];
        yield 'negative ecotax' => [['ecotax_tax_excl' => -0.5], 'ecotax_tax_excl'];
        yield 'negative unit price' => [['unit_price_tax_excl' => -2], 'unit_price_tax_excl'];
        yield 'unknown out-of-stock behaviour' => [['out_of_stock' => 'backorder'], 'out_of_stock'];
        yield 'available date not a date' => [['available_date' => '12/01/2027'], 'YYYY-MM-DD'];
        yield 'available date that does not exist' => [['available_date' => '2027-02-30'], 'YYYY-MM-DD'];
        yield 'negative low stock threshold' => [['low_stock_threshold' => -1], 'low_stock_threshold'];
        yield 'unknown redirect type' => [['redirect_type' => '307-product', 'redirect_target_id' => 3], 'redirect_type'];
        yield 'redirect target without type' => [['redirect_target_id' => 3], 'needs redirect_type'];
        yield 'product redirect without target' => [['redirect_type' => '301-product'], 'needs redirect_target_id'];
        yield 'target with an error page' => [['redirect_type' => '410', 'redirect_target_id' => 3], 'sends nobody anywhere'];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('invalidUpdateProvider')]
    public function testProductUpdate_InvalidNewArgument_IsRefusedBeforeTheService(array $arguments, string $message): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        ($this->tool($service, 'product_update')->handler)(new Args(['id_product' => 47] + $arguments), $this->context(self::FULL));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsafeHtmlProvider(): iterable
    {
        yield 'srcdoc in description' => ['description', '<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>'];
        yield 'encoded link in short description' => ['description_short', '<a href="javascript&colon;alert(1)">x</a>'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function stringAtItsLimitProvider(): iterable
    {
        yield 'MPN of 40 characters' => ['mpn', str_repeat('M', 40), str_repeat('M', 40)];
        yield 'UPC of 12 digits' => ['upc', str_repeat('1', 12), str_repeat('1', 12)];
        yield 'EAN-13 of 13 digits' => ['ean13', str_repeat('1', 13), str_repeat('1', 13)];
        // The limit applies to the saved value: the padding is trimmed before the length is checked.
        yield 'MPN of 40 characters wrapped in spaces' => ['mpn', '  ' . str_repeat('M', 40) . '  ', str_repeat('M', 40)];
    }

    #[DataProvider('stringAtItsLimitProvider')]
    public function testProductUpdate_StringAtItsLimit_ReachesTheService(string $argument, string $value, string $expected): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, $argument => $value]);

        self::assertSame($expected, $changes->scalarFields[$argument]);
    }

    public function testProductUpdate_StockAndPriceFields_ReachTheServiceAsProductProperties(): void
    {
        $changes = $this->capture('product_update', [
            'id_product' => 47,
            'on_sale' => true,
            'ecotax_tax_excl' => 0.5,
            'unit_price_tax_excl' => 12.5,
            'unity' => ' per kg ',
            'low_stock_threshold' => 3,
            'low_stock_alert' => true,
            'isbn' => '978-2-07-036822-8',
            'available_date' => '2027-01-15',
        ]);

        self::assertSame([
            'isbn' => '978-2-07-036822-8',
            'ecotax' => 0.5,
            'unit_price' => 12.5,
            'unity' => 'per kg',
            'on_sale' => true,
            'low_stock_alert' => true,
            'available_date' => '2027-01-15',
            'low_stock_threshold' => 3,
        ], $changes->scalarFields);
        self::assertNull($changes->priceTaxIncl);
        self::assertNull($changes->outOfStock);
        self::assertNull($changes->redirect);
    }

    public function testProductUpdate_EmptyAvailableDateAndNullThreshold_ClearThem(): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, 'available_date' => '', 'low_stock_threshold' => null]);

        // PrestaShop's empty date, and NULL in the nullable column.
        self::assertSame(['available_date' => '0000-00-00', 'low_stock_threshold' => null], $changes->scalarFields);
        self::assertFalse($changes->isEmpty());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function outOfStockProvider(): iterable
    {
        yield 'deny' => ['deny', 0];
        yield 'allow' => ['allow', 1];
        yield 'shop default' => ['default', 2];
    }

    #[DataProvider('outOfStockProvider')]
    public function testProductUpdate_OutOfStock_IsTheStoredValue(string $argument, int $stored): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, 'out_of_stock' => $argument]);

        self::assertSame($stored, $changes->outOfStock);
        self::assertSame([], $changes->scalarFields);
    }

    public function testProductUpdate_PriceTaxIncluded_IsLeftToTheServiceToConvert(): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, 'price_tax_incl' => 19.99, 'id_tax_rules_group' => 2]);

        self::assertSame(19.99, $changes->priceTaxIncl);
        self::assertArrayNotHasKey('price', $changes->scalarFields);
        self::assertSame(2, $changes->idTaxRulesGroup);
    }

    public function testProductCreate_PriceTaxIncludedInsteadOfExcluded_IsEnough(): void
    {
        $changes = $this->capture('product_create', ['name' => 'Box', 'price_tax_incl' => 24]);

        self::assertSame(24.0, $changes->priceTaxIncl);
    }

    public function testProductCreate_NoPriceAtAll_IsRefused(): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::never())->method('create');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('price_tax_incl');

        ($this->tool($service, 'product_create')->handler)(new Args(['name' => 'Box']), $this->context(self::FULL));
    }

    public function testProductUpdate_RedirectToTheMainCategory_HasNoTarget(): void
    {
        $changes = $this->capture('product_update', ['id_product' => 47, 'active' => false, 'redirect_type' => '301-category']);

        self::assertNotNull($changes->redirect);
        self::assertSame('301-category', $changes->redirect->type);
        self::assertSame(0, $changes->redirect->targetId);
        self::assertFalse($changes->scalarFields['active']);
    }

    public function testProductUpdate_LabelsInStockAndOutOfStock_AreTranslatableFieldsOf255Characters(): void
    {
        $languages = $this->createMock(LanguageResolver::class);
        $languages->expects(self::exactly(2))
            ->method('toLangValues')
            ->willReturnCallback(static function (mixed $value, string $argument, int $idShop, int $defaultIdLang, bool $creation, int $maxLength): array {
                self::assertSame(255, $maxLength, $argument);

                return [1 => (string) $value];
            });
        $captured = null;
        $service = $this->createMock(ProductService::class);
        $service->expects(self::once())->method('update')->willReturnCallback(
            static function (int $id, ProductChanges $changes) use (&$captured): array {
                $captured = $changes;

                return ['id_product' => $id];
            }
        );

        foreach ((new ProductTools($service, $languages))->getTools() as $tool) {
            if ('product_update' === $tool->name) {
                ($tool->handler)(new Args(['id_product' => 47, 'available_now' => 'Ships in 24 h', 'available_later' => 'Ships in 3 weeks']), $this->context(self::FULL));
            }
        }

        self::assertInstanceOf(ProductChanges::class, $captured);
        self::assertSame(['available_now' => [1 => 'Ships in 24 h'], 'available_later' => [1 => 'Ships in 3 weeks']], $captured->langFields);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function confirmOverLimitProvider(): iterable
    {
        yield 'not given' => [[], false];
        yield 'confirmed' => [['confirm_over_limit' => true], true];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('confirmOverLimitProvider')]
    public function testProductUpdate_ConfirmOverLimit_IsPassedToThePriceGuard(array $arguments, bool $confirmed): void
    {
        $captured = null;
        $service = $this->createMock(ProductService::class);
        $service->expects(self::once())->method('update')->willReturnCallback(
            static function (int $id, ProductChanges $changes, int $idShop, int $idLang, \Employee $employee, bool $allShops, ?GuardedCall $call) use (&$captured): array {
                $captured = $call;

                return ['id_product' => $id];
            }
        );

        ($this->tool($service, 'product_update')->handler)(new Args(['id_product' => 47, 'price_tax_excl' => 90] + $arguments), $this->context(self::FULL));

        self::assertInstanceOf(GuardedCall::class, $captured);
        self::assertSame('product_update', $captured->tool);
        self::assertSame($confirmed, $captured->confirmed);
    }

    /**
     * @return iterable<string, array{string, int|null, string, int}>
     */
    public static function versionLimitProvider(): iterable
    {
        // PrestaShop 9 declares the size of unity; 8.1 does not: the column (255) is the limit then.
        yield 'unity, PrestaShop 8.1 (no size)' => ['unity', null, 'unity', 255];
        yield 'unity, PrestaShop 9 (size 255)' => ['unity', 255, 'unity', 255];
        yield 'isbn, size given by the shop' => ['isbn', 32, 'isbn', 32];
        yield 'isbn, no size in the definition' => ['isbn', null, 'isbn', 32];
    }

    #[DataProvider('versionLimitProvider')]
    public function testProductUpdate_StringLimits_FollowTheRunningShop(string $argument, ?int $size, string $property, int $limit): void
    {
        $definition = \Product::$definition;
        \Product::$definition['fields'][$property] = null === $size ? ['type' => 3] : ['type' => 3, 'size' => $size];

        try {
            $changes = $this->capture('product_update', ['id_product' => 47, $argument => str_repeat('9', $limit)]);
            self::assertSame(str_repeat('9', $limit), $changes->scalarFields[$property]);

            $this->expectException(InvalidArgumentsException::class);
            $this->expectExceptionMessage(sprintf('"%s" cannot exceed %d', $argument, $limit));
            $service = $this->createMock(ProductService::class);
            $service->expects(self::never())->method('update');
            ($this->tool($service, 'product_update')->handler)(new Args(['id_product' => 47, $argument => str_repeat('9', $limit + 1)]), $this->context(self::FULL));
        } finally {
            \Product::$definition = $definition;
        }
    }

    public function testProductCreate_GtinOfFourteenDigitsWhereTheShopAllowsIt_ReachesTheService(): void
    {
        // PrestaShop 9 declares ean13 with Gtin::MAX_LENGTH (14): the size of the running shop wins.
        $definition = \Product::$definition;
        \Product::$definition['fields']['ean13'] = ['type' => 3, 'validate' => 'isGtin', 'size' => 14];

        try {
            $changes = $this->capture('product_create', ['name' => 'Box', 'price_tax_excl' => 1.0, 'ean13' => str_repeat('1', 14)]);
            self::assertSame(str_repeat('1', 14), $changes->scalarFields['ean13']);

            $this->expectException(InvalidArgumentsException::class);
            $this->expectExceptionMessage('"ean13" cannot exceed 14');
            $service = $this->createMock(ProductService::class);
            $service->expects(self::never())->method('create');
            ($this->tool($service, 'product_create')->handler)(
                new Args(['name' => 'Box', 'price_tax_excl' => 1.0, 'ean13' => str_repeat('1', 15)]),
                $this->context(self::FULL)
            );
        } finally {
            \Product::$definition = $definition;
        }
    }

    #[DataProvider('unsafeHtmlProvider')]
    public function testProductUpdate_ScriptInHtmlDescription_IsRefusedBeforeTheService(string $argument, string $html): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($argument);

        ($this->toolKeepingTexts($service, 'product_update')->handler)(
            new Args(['id_product' => 47, $argument => ['fr' => '<p>Ok</p>', 'en' => $html]]),
            $this->context(self::FULL)
        );
    }

    public function testProductUpdate_OrdinaryHtmlDescription_ReachesTheService(): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::once())->method('update')->willReturn(['id_product' => 47]);

        ($this->toolKeepingTexts($service, 'product_update')->handler)(
            new Args(['id_product' => 47, 'description' => '<p><a href="https://example.com">Guide</a></p>']),
            $this->context(self::FULL)
        );
    }

    public function testProductUpdate_MetaTitle_IsCheckedAgainstTheColumnLength(): void
    {
        $languages = $this->createMock(LanguageResolver::class);
        $languages->expects(self::once())
            ->method('toLangValues')
            ->with('Baume', 'meta_title', 1, self::anything(), false, 128)
            ->willReturn([1 => 'Baume']);
        $service = $this->createStub(ProductService::class);
        $service->method('update')->willReturn(['id_product' => 47]);

        foreach ((new ProductTools($service, $languages))->getTools() as $tool) {
            if ('product_update' === $tool->name) {
                ($tool->handler)(new Args(['id_product' => 47, 'meta_title' => 'Baume']), $this->context(self::FULL));
            }
        }
    }

    public function testProductGet_Description_ExplainsHowThePriceTaxIncludedIsMade(): void
    {
        $description = $this->tool($this->createStub(ProductService::class), 'product_get')->description;

        self::assertStringContainsString('price_tax_incl = price_tax_excl * (1 + tax_rate_applied / 100) + ecotax_tax_incl', $description);
        self::assertStringContainsString('tax_rate is the rate of the tax rules group', $description);
    }

    public function testSchemas_CreateAndUpdate_AdvertiseTheNewArguments(): void
    {
        $service = $this->createStub(ProductService::class);
        foreach (['product_create', 'product_update'] as $name) {
            $properties = $this->tool($service, $name)->properties;
            self::assertSame(['standard', 'virtual'], $properties['product_type']['enum'], $name);
            self::assertSame(['deny', 'allow', 'default'], $properties['out_of_stock']['enum'], $name);
            self::assertStringContainsString('the product and all its combinations', $properties['out_of_stock']['description'], $name);
            self::assertContains('301-category', $properties['redirect_type']['enum'], $name);
            self::assertArrayHasKey('price_tax_incl', $properties, $name);
            self::assertArrayHasKey('anyOf', $properties['low_stock_threshold'], $name);
            self::assertSame('array', $properties['accessory_ids']['type'], $name);
            self::assertArrayHasKey('anyOf', $properties['tags'], $name);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function capture(string $toolName, array $arguments): ProductChanges
    {
        $captured = null;
        $service = $this->createMock(ProductService::class);
        $method = 'product_create' === $toolName ? 'create' : 'update';
        $service->expects(self::once())
            ->method($method)
            ->willReturnCallback(static function (mixed ...$parameters) use (&$captured): array {
                foreach ($parameters as $parameter) {
                    if ($parameter instanceof ProductChanges) {
                        $captured = $parameter;
                    }
                }

                return ['id_product' => 47];
            });

        ($this->tool($service, $toolName)->handler)(new Args($arguments), $this->context(self::FULL));

        self::assertInstanceOf(ProductChanges::class, $captured);

        return $captured;
    }

    public function testProductUpdate_QuantityWithAllShops_PassesTheEmployeeAndAllShopsToTheService(): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::once())
            ->method('update')
            ->with(47, self::callback(static fn (ProductChanges $changes): bool => 12 === $changes->quantity), 1, 1, self::isInstanceOf(\Employee::class), true)
            ->willReturn(['id_product' => 47]);

        ($this->tool($service, 'product_update')->handler)(new Args(['id_product' => 47, 'quantity' => 12, 'all_shops' => true]), $this->context(self::FULL));
    }

    public function testProductCreate_Quantity_PassesTheEmployeeAndNoAllShopsByDefault(): void
    {
        $service = $this->createMock(ProductService::class);
        $service->expects(self::once())
            ->method('create')
            ->with(self::callback(static fn (ProductChanges $changes): bool => 5 === $changes->quantity), 1, 1, self::isInstanceOf(\Employee::class), false)
            ->willReturn(['id_product' => 9]);

        ($this->tool($service, 'product_create')->handler)(new Args(['name' => 'Draft', 'price_tax_excl' => 10, 'quantity' => 5]), $this->context(self::FULL));
    }

    private function tool(ProductService $service, string $name): ToolDefinition
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('toLangValues')->willReturn([1 => 'Draft']);
        $languages->method('languageIds')->willReturn([1, 2]);
        $languages->method('resolveIdLang')->willReturnCallback(
            static fn (?string $iso, int $idShop, int $default): int => match (null === $iso ? null : strtolower($iso)) {
                'en' => 2,
                'fr' => 1,
                null, '' => $default,
                default => throw new InvalidArgumentsException(sprintf('Unknown or inactive language "%s".', $iso)),
            }
        );

        foreach ((new ProductTools($service, $languages))->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    /**
     * A tool whose language resolver keeps the texts given, keyed fr = 1, en = 2.
     */
    private function toolKeepingTexts(ProductService $service, string $name): ToolDefinition
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('toLangValues')->willReturnCallback(
            static fn (mixed $value): array => is_string($value) ? [1 => $value] : [1 => (string) ($value['fr'] ?? ''), 2 => (string) ($value['en'] ?? '')]
        );

        foreach ((new ProductTools($service, $languages))->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    /**
     * @param list<Capability> $effective
     */
    private function context(array $effective): AuthContext
    {
        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
