<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductDuplicationGateway;
use Mintfull\MintyMcpServer\Catalog\ProductDuplicationRepository;
use Mintfull\MintyMcpServer\Catalog\ProductDuplicator;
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
            ['id_product_attribute' => 21, 'reference' => 'PULL-1-S', 'ean13' => '', 'upc' => '', 'mpn' => ''],
        ]);
        $this->repository->method('combinationIdentifierCount')->willReturnCallback(fn (): int => $this->combinationIdentifierCount);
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
        // 1 product + 2 * 249 combinations (with their stock line) + 1 specific price = 500 history objects: the limit of one change.
        yield 'combinations' => [['combinations' => 249, 'images' => 0, 'specific_prices' => 1], 8, 'objects'];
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
        $this->contents = ['combinations' => 248, 'images' => 0, 'specific_prices' => 2] + $this->contents;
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
        self::assertStringContainsString('SUM((pa.`reference` <> \'\') + (pa.`ean13` <> \'\') + (pa.`upc` <> \'\') + (pa.`mpn` <> \'\'))', $db->queries[0]);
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
}
