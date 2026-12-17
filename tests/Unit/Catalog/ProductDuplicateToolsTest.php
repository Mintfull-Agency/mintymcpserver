<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductDuplicationGateway;
use Mintfull\MintyMcpServer\Catalog\ProductDuplicationRepository;
use Mintfull\MintyMcpServer\Catalog\ProductDuplicator;
use Mintfull\MintyMcpServer\CatalogStructure\ShopLinks;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\McpServer;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\DenialReason;
use Mintfull\MintyMcpServer\Security\RateLimiter;
use Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure\CatalogStructureTestCase;
use Mintfull\MintyMcpServer\Tool\ProductDuplicateTools;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Product 7 "Pull" / "Sweater" (reference PULL-1, EAN 3700000000017) on shop 1, with two
 * combinations: 21 (reference PULL-1-S) and 22 (no identifier).
 */
final class ProductDuplicateToolsTest extends CatalogStructureTestCase
{
    private ProductDuplicationRepository&MockObject $repository;
    private ProductDuplicationGateway&MockObject $gateway;
    private ProductDuplicateTools $tools;

    /** @var array<string, mixed> */
    private array $source = [
        'id_product' => 7,
        'reference' => 'PULL-1',
        'ean13' => '3700000000017',
        'upc' => '',
        'isbn' => '',
        'mpn' => '',
        'product_type' => 'combinations',
        'active' => true,
        'visibility' => 'both',
    ];

    /** @var array<string, int> */
    private array $contents = [
        'combinations' => 2, 'images' => 3, 'specific_prices' => 1, 'features' => 4, 'attachments' => 1, 'categories' => 2,
        'accessories' => 0, 'tags' => 2, 'customization_fields' => 0, 'carriers' => 0, 'suppliers' => 1, 'pack_items' => 0, 'virtual_files' => 0,
    ];

    private int $combinationIdentifierCount = 1;
    private int $imageFormats = 8;
    private ?int $allImages = null;
    private ?int $allSpecificPrices = null;

    /** @var list<string> */
    private array $extraFormats = [];

    /** @var list<array<string, mixed>> calls of the gateway duplicate() */
    private array $duplicated = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createMock(ProductDuplicationRepository::class);
        $this->gateway = $this->createMock(ProductDuplicationGateway::class);
        $languages = $this->languages();
        $this->tools = new ProductDuplicateTools(new ProductDuplicator($this->repository, $this->gateway, $this->scope(), $languages), $languages);

        $this->repository->method('source')->willReturnCallback(fn (int $id, int $idShop): ?array => 7 === $id && 1 === $idShop ? $this->source : null);
        $this->repository->method('texts')->willReturn([
            1 => ['name' => 'Pull', 'link_rewrite' => 'pull'],
            2 => ['name' => 'Sweater', 'link_rewrite' => 'sweater'],
        ]);
        $this->repository->method('contents')->willReturnCallback(fn (int $id): array => $this->contents);
        $this->repository->method('combinationIdentifiers')->willReturn([
            ['id_product_attribute' => 21, 'reference' => 'PULL-1-S', 'ean13' => '', 'upc' => '', 'isbn' => '', 'mpn' => ''],
        ]);
        $this->repository->method('combinationIdentifierCount')->willReturnCallback(fn (): int => $this->combinationIdentifierCount);
        $this->repository->method('allImageCount')->willReturnCallback(fn (): int => $this->allImages ?? $this->contents['images']);
        $this->repository->method('allSpecificPriceCount')->willReturnCallback(fn (): int => $this->allSpecificPrices ?? $this->contents['specific_prices']);
        $this->gateway->method('extraImageFormats')->willReturnCallback(fn (): array => $this->extraFormats);
        $this->gateway->method('productImageFormats')->willReturnCallback(fn (): int => $this->imageFormats);
        $this->gateway->method('copyNamePattern')->willReturnCallback(static fn (int $idLang): string => 1 === $idLang ? 'copie de %s' : 'copy of %s');
        $this->gateway->method('linkRewrite')->willReturnCallback(static fn (string $text): string => strtolower(str_replace(' ', '-', $text)));
        $this->gateway->method('isValidName')->willReturnCallback(static fn (string $name): bool => 1 !== preg_match('/[<>;=#{}]/', $name));
        $this->gateway->method('duplicate')->willReturnCallback(function (int $idSource, int $idShop, array $names, array $links, bool $withImages): int {
            $this->duplicated[] = ['source' => $idSource, 'shop' => $idShop, 'names' => $names, 'links' => $links, 'with_images' => $withImages];

            return 42;
        });
    }

    public function testContract_RequiresTheCreateRightOfProductCreate(): void
    {
        $this->assertToolContracts($this->tools, ['product_duplicate' => [Capability::PRODUCTS_CREATE, false, false, false]]);
        self::assertSame(['id_product'], $this->tool($this->tools, 'product_duplicate')->required);
    }

    public function testDryRun_ByDefault_WritesNothingAndCountsWhatWouldBeCopied(): void
    {
        $this->gateway->expects(self::never())->method('duplicate');

        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);

        self::assertTrue($result['dry_run']);
        self::assertSame($this->contents, $result['will_copy']);
        self::assertSame(['fr' => 'copie de Pull', 'en' => 'copy of Sweater'], $result['name']);
        self::assertSame(['fr' => 'copie-de-pull', 'en' => 'copy-of-sweater'], $result['link_rewrite']);
        self::assertFalse($result['active']);
        self::assertStringContainsString('Nothing was created', $result['note']);
    }

    public function testDryRun_WithoutImages_CountsNoImage(): void
    {
        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'with_images' => false]);

        self::assertSame(0, $result['will_copy']['images']);
        self::assertSame(2, $result['will_copy']['combinations']);
    }

    public function testDryRun_DuplicatedIdentifiers_AreWarned(): void
    {
        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);

        self::assertSame(3, $result['warnings_count']);
        self::assertSame(
            [['reference', 'PULL-1', null], ['ean13', '3700000000017', null], ['reference', 'PULL-1-S', 21]],
            array_map(static fn (array $warning): array => [$warning['field'], $warning['value'], $warning['combination_id']], $result['warnings'])
        );
        self::assertStringContainsString('will exist twice', $result['warnings'][0]['message']);
    }

    public function testDryRun_NoIdentifier_HasNoWarning(): void
    {
        $this->source['reference'] = '';
        $this->source['ean13'] = '';
        $this->repository = $this->createMock(ProductDuplicationRepository::class);
        $this->repository->method('source')->willReturn($this->source);
        $this->repository->method('texts')->willReturn([1 => ['name' => 'Pull', 'link_rewrite' => 'pull']]);
        $this->repository->method('contents')->willReturn($this->contents);
        $this->repository->method('combinationIdentifiers')->willReturn([]);
        $this->repository->method('combinationIdentifierCount')->willReturn(0);
        $tools = new ProductDuplicateTools(new ProductDuplicator($this->repository, $this->gateway, $this->scope(), $this->languages()), $this->languages());

        $result = $this->call($tools, 'product_duplicate', ['id_product' => 7]);

        self::assertSame([], $result['warnings']);
        self::assertSame(0, $result['warnings_count']);
    }

    public function testRealRun_CreatesAnInactiveCopyAndKeepsTheWarnings(): void
    {
        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'dry_run' => false]);

        self::assertTrue($result['duplicated']);
        self::assertSame(42, $result['id_product']);
        self::assertFalse($result['active']);
        self::assertSame(3, $result['warnings_count']);
        self::assertSame($this->contents, $result['copied']);
        self::assertStringContainsString('change_revert deletes the copy', $result['note']);
        self::assertCount(1, $this->duplicated);
        self::assertSame(7, $this->duplicated[0]['source']);
        self::assertSame(1, $this->duplicated[0]['shop']);
        self::assertSame([1 => 'copie de Pull', 2 => 'copy of Sweater'], $this->duplicated[0]['names']);
        self::assertTrue($this->duplicated[0]['with_images']);
    }

    public function testRealRun_GivenNamePerLanguage_OverridesTheCopyName(): void
    {
        $this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'dry_run' => false, 'name' => ['en' => 'Blue sweater'], 'with_images' => false]);

        self::assertSame([1 => 'copie de Pull', 2 => 'Blue sweater'], $this->duplicated[0]['names']);
        self::assertSame([1 => 'copie-de-pull', 2 => 'blue-sweater'], $this->duplicated[0]['links']);
        self::assertFalse($this->duplicated[0]['with_images']);
    }

    public function testRealRun_LongName_IsCutToTheFieldLength(): void
    {
        $this->repository = $this->createMock(ProductDuplicationRepository::class);
        $this->repository->method('source')->willReturn($this->source);
        $this->repository->method('texts')->willReturn([2 => ['name' => str_repeat('x', 128), 'link_rewrite' => 'x']]);
        $this->repository->method('contents')->willReturn($this->contents);
        $this->repository->method('combinationIdentifiers')->willReturn([]);
        $tools = new ProductDuplicateTools(new ProductDuplicator($this->repository, $this->gateway, $this->scope(), $this->languages()), $this->languages());

        $this->call($tools, 'product_duplicate', ['id_product' => 7, 'dry_run' => false]);

        self::assertSame(ProductDuplicator::NAME_MAX_LENGTH, mb_strlen($this->duplicated[0]['names'][2]));
    }

    public function testInvalidName_IsRefusedBeforeAnyWrite(): void
    {
        $this->gateway->expects(self::never())->method('duplicate');

        $this->expectException(InvalidArgumentsException::class);
        $this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'dry_run' => false, 'name' => 'Pull <b>']);
    }

    public function testSourceNotFound_IsNotFound(): void
    {
        $this->gateway->expects(self::never())->method('duplicate');

        $this->expectException(NotFoundException::class);
        $this->call($this->tools, 'product_duplicate', ['id_product' => 99, 'dry_run' => false]);
    }

    public function testMultistore_ProductOnOtherShops_TellsTheCopyStaysOnThisShop(): void
    {
        $this->shops['product:7'] = [1, 2];

        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);

        self::assertStringContainsString('"Outlet" (#2)', implode(' ', $result['notes']));
    }

    public function testShopLinks_KnowTheShopsOfAProduct(): void
    {
        // The other tests mock ShopLinks, which refuses a table it does not know.
        $db = new \Db();
        $db->rows = [['id_shop' => '1'], ['id_shop' => '2']];

        self::assertSame([1, 2], (new ShopLinks($db))->shopsOf('product', 7));
        self::assertStringContainsString('product_shop` WHERE `id_product` = 7', $db->queries[0]);
    }

    public function testDryRun_SmallProduct_IsNotTooLarge(): void
    {
        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);

        self::assertFalse($result['too_large']);
        self::assertNull($result['too_large_reason']);
    }

    /**
     * @return iterable<string, array{array<string, int>, int, string}>
     */
    public static function tooLargeProducts(): iterable
    {
        // 2 for the product + 2 * 248 combinations (with their stock lines) + 2 specific prices = 500 history objects: the limit of one change.
        yield 'combinations' => [['combinations' => 248, 'images' => 0, 'specific_prices' => 2], 8, 'objects'];
        // 100 images * (14 formats + original) = 1,500 files: still allowed; 15 formats is not.
        yield 'image files' => [['combinations' => 0, 'images' => 100, 'specific_prices' => 0], 15, 'image files'];
    }

    /**
     * @param array<string, int> $contents
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('tooLargeProducts')]
    public function testTooLarge_DryRunReportsItAndRealRunRefusesBeforeAnyWrite(array $contents, int $formats, string $reason): void
    {
        $this->contents = $contents + $this->contents;
        $this->imageFormats = $formats;
        $this->gateway->expects(self::never())->method('duplicate');

        $preview = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);
        self::assertTrue($preview['too_large']);
        self::assertStringContainsString($reason, (string) $preview['too_large_reason']);

        try {
            $this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'dry_run' => false]);
            self::fail('A product too large to copy must be refused.');
        } catch (InvalidArgumentsException $e) {
            self::assertStringContainsString('back office', (string) $e->hint());
        }
    }

    public function testJustUnderTheLimits_IsDuplicated(): void
    {
        $this->contents = ['combinations' => 248, 'images' => 0, 'specific_prices' => 1] + $this->contents;
        $this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'dry_run' => false]);

        $this->contents = ['combinations' => 0, 'images' => 100, 'specific_prices' => 0] + $this->contents;
        $this->imageFormats = 14;
        $this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'dry_run' => false]);

        self::assertCount(2, $this->duplicated);
    }

    public function testWarningsCount_IsTheRealCountBeyondTheSample(): void
    {
        $this->combinationIdentifierCount = 240;

        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);

        self::assertSame(242, $result['warnings_count']);
        self::assertLessThanOrEqual(ProductDuplicator::MAX_WARNINGS, count($result['warnings']));
    }

    public function testRepository_IdentifierCount_SumsEveryCombinationOfTheShop(): void
    {
        $db = new \Db();
        $db->value = '57';

        self::assertSame(57, (new ProductDuplicationRepository($db))->combinationIdentifierCount(7, 1));
        self::assertStringContainsString('SUM((pa.`reference` <> \'\') + (pa.`ean13` <> \'\') + (pa.`upc` <> \'\') + (pa.`isbn` <> \'\') + (pa.`mpn` <> \'\'))', $db->queries[0]);
        self::assertStringContainsString('pas.`id_shop` = 1 WHERE pa.`id_product` = 7', $db->queries[0]);
        self::assertStringNotContainsString('LIMIT', $db->queries[0]);
    }

    public function testGateway_Multistore_RemovesTheRowsTheCoreWroteOnOtherShops(): void
    {
        \Shop::$multistore = true;
        $db = new \Db();

        (new ProductDuplicationGateway($this->createStub(ModuleLogger::class), $db))->removeRowsOfOtherShops(42, 1);

        self::assertSame([
            'DELETE product_carrier WHERE `id_product` = 42 AND `id_shop` <> 1',
            'DELETE image_shop WHERE `id_product` = 42 AND `id_shop` <> 1',
            'DELETE specific_price WHERE `id_product` = 42 AND `id_shop` NOT IN (0, 1)',
        ], $db->queries);
    }

    public function testGateway_SingleShop_RemovesNothing(): void
    {
        $db = new \Db();

        (new ProductDuplicationGateway($this->createStub(ModuleLogger::class), $db))->removeRowsOfOtherShops(42, 1);

        self::assertSame([], $db->queries);
    }

    public function testWithoutTheCreateRight_IsDenied(): void
    {
        $this->gateway->expects(self::never())->method('duplicate');
        $registry = new ToolRegistry();
        $registry->addProvider($this->tools);
        $server = new McpServer($registry, $this->createStub(AuditLogRepository::class), $this->createStub(RateLimiter::class), '1.0.0', 'Test shop', $this->createStub(ModuleLogger::class));

        $effective = [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE, Capability::PRODUCTS_DELETE];
        $denials = [];
        foreach (Capability::cases() as $capability) {
            if (!in_array($capability, $effective, true)) {
                $denials[$capability->value] = DenialReason::NOT_GRANTED_TO_TOKEN;
            }
        }
        $context = new AuthContext(
            new Token(1, 5, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(5),
            1,
            1,
            new AccessReport($effective, $denials),
            '127.0.0.1'
        );

        $response = $server->handleMessage(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'product_duplicate', 'arguments' => ['id_product' => 7, 'dry_run' => false]]],
            $context
        );

        self::assertIsArray($response);
        self::assertTrue($response['result']['isError']);
        self::assertSame('permission_denied', $response['result']['structuredContent']['error']['code']);
        self::assertStringContainsString('products.create', $response['result']['content'][0]['text']);
    }

    public function testImagesOfOtherShops_CountTowardsTheGuardAsTheCoreClonesThem(): void
    {
        $this->contents['images'] = 10;
        $this->allImages = 120;
        $this->imageFormats = 12;

        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);

        self::assertSame(10, $result['will_copy']['images']);
        self::assertTrue($result['too_large']);
        self::assertStringContainsString('1560 image files', (string) $result['too_large_reason']);

        // Without images nothing is cloned.
        self::assertFalse($this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'with_images' => false])['too_large']);
    }

    public function testSpecificPricesOfOtherShops_CountTowardsTheGuardAsTheCoreClonesThem(): void
    {
        $this->contents = ['combinations' => 200, 'images' => 0, 'specific_prices' => 0] + $this->contents;
        $this->allSpecificPrices = 98;

        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);

        self::assertSame(0, $result['will_copy']['specific_prices']);
        self::assertTrue($result['too_large']);
        self::assertStringContainsString('98 specific prices make about 500 objects', (string) $result['too_large_reason']);
    }

    public function testRepository_SpecificPrices_LeaveOutTheOnesTheCopyLoses(): void
    {
        $db = new \Db();
        $db->value = '12';
        $repository = new ProductDuplicationRepository($db);

        $repository->contents(7, 1);
        self::assertStringContainsString('`id_shop` IN (0, 1) AND (`id_product_attribute` = 0 OR `id_product_attribute` IN (SELECT `id_product_attribute` FROM', $db->queries[0]);

        self::assertSame(12, $repository->allSpecificPriceCount(7));
        self::assertStringNotContainsString('id_shop', $db->queries[1]);
    }

    public function testGateway_PricesStillOnACombinationOfTheSource_AreRemoved(): void
    {
        $db = new \Db();

        (new ProductDuplicationGateway($this->createStub(ModuleLogger::class), $db))->removePricesOfSourceCombinations(42);

        self::assertCount(1, $db->queries);
        self::assertStringStartsWith('DELETE specific_price WHERE `id_product` = 42 AND `id_product_attribute` <> 0 AND `id_product_attribute` NOT IN (SELECT', $db->queries[0]);
    }

    public function testImagePlan_DropsTheClonesOfImagesNotOnTheShopAndKeepsItsCover(): void
    {
        $plan = ProductDuplicationGateway::imagePlan(
            [
                ['id_image' => 3, 'position' => 2, 'on_shop' => 1, 'cover' => 1],
                ['id_image' => 1, 'position' => 1, 'on_shop' => 0, 'cover' => 0],
                ['id_image' => 5, 'position' => 3, 'on_shop' => 0, 'cover' => 0],
            ],
            [['id_image' => 12, 'position' => 2], ['id_image' => 13, 'position' => 3], ['id_image' => 11, 'position' => 1]]
        );

        self::assertSame(['drop' => [11, 13], 'cover' => 12], $plan);
    }

    public function testImagePlan_ClonesMissing_Fails(): void
    {
        $this->expectException(\RuntimeException::class);
        ProductDuplicationGateway::imagePlan([['id_image' => 1, 'position' => 1, 'on_shop' => 1, 'cover' => 1]], []);
    }

    public function testGateway_SingleShop_KeepsEveryImage(): void
    {
        $db = new \Db();

        (new ProductDuplicationGateway($this->createStub(ModuleLogger::class), $db))->dropImagesNotOnShop(7, 42, 1);

        self::assertSame([], $db->queries);
    }

    public function testCutSlug_LongSlug_IsCutAtTheLastHyphen(): void
    {
        $slug = str_repeat('abcd-', 30);

        $cut = ProductDuplicator::cutSlug($slug);

        self::assertLessThanOrEqual(ProductDuplicator::NAME_MAX_LENGTH, strlen($cut));
        self::assertSame(str_repeat('abcd-', 24) . 'abcd', $cut);
        self::assertSame(str_repeat('x', 128), ProductDuplicator::cutSlug(str_repeat('x', 200)));
        self::assertSame('short-slug', ProductDuplicator::cutSlug('short-slug'));
    }

    public function testTransliteratedName_LongerSlugIsCutAndTheNameAccepted(): void
    {
        $gateway = $this->createMock(ProductDuplicationGateway::class);
        // A transliteration that doubles each character (ß => ss, æ => ae...).
        $gateway->method('linkRewrite')->willReturnCallback(static fn (string $text): string => str_repeat('s', 2 * mb_strlen($text)));
        $gateway->method('isValidName')->willReturn(true);
        $gateway->method('copyNamePattern')->willReturn('copy of %s');
        $gateway->method('extraImageFormats')->willReturn([]);
        $gateway->method('productImageFormats')->willReturn(8);
        $links = [];
        $gateway->method('duplicate')->willReturnCallback(static function (int $idSource, int $idShop, array $names, array $linkRewrites) use (&$links): int {
            $links = $linkRewrites;

            return 42;
        });
        $tools = new ProductDuplicateTools(new ProductDuplicator($this->repository, $gateway, $this->scope(), $this->languages()), $this->languages());

        $this->call($tools, 'product_duplicate', ['id_product' => 7, 'dry_run' => false, 'name' => str_repeat('ß', 100)]);

        self::assertSame(128, strlen($links[1]));
        self::assertSame(128, strlen($links[2]));
    }

    public function testNameForALanguageWithoutText_IsReportedInTheNotes(): void
    {
        $this->repository = $this->createMock(ProductDuplicationRepository::class);
        $this->repository->method('source')->willReturn($this->source);
        $this->repository->method('texts')->willReturn([1 => ['name' => 'Pull', 'link_rewrite' => 'pull']]);
        $this->repository->method('contents')->willReturn($this->contents);
        $tools = new ProductDuplicateTools(new ProductDuplicator($this->repository, $this->gateway, $this->scope(), $this->languages()), $this->languages());

        $result = $this->call($tools, 'product_duplicate', ['id_product' => 7, 'name' => ['fr' => 'Pull bleu', 'en' => 'Blue sweater']]);

        self::assertSame(['fr' => 'Pull bleu'], $result['name']);
        self::assertStringContainsString('The name given for en was not used', implode(' ', $result['notes']));
    }

    public function testOtherImageFormats_AreToBeRegenerated(): void
    {
        $this->extraFormats = ['webp', 'avif'];

        $notes = implode(' ', $this->call($this->tools, 'product_duplicate', ['id_product' => 7])['notes']);
        self::assertStringContainsString('regenerate the WEBP and AVIF thumbnails', $notes);

        $notes = implode(' ', $this->call($this->tools, 'product_duplicate', ['id_product' => 7, 'with_images' => false])['notes']);
        self::assertStringNotContainsString('thumbnails', $notes);
    }

    public function testIsbn_IsWarnedToo(): void
    {
        $this->source['isbn'] = '978-2-07-036822-8';

        $result = $this->call($this->tools, 'product_duplicate', ['id_product' => 7]);

        self::assertContains('isbn', array_column($result['warnings'], 'field'));
    }
}
