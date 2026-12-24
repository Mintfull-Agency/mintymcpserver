<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\Catalog\ProductShopPlan;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\History\ProductLinks;
use Mintfull\MintyMcpServer\History\RevertFailed;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\CatalogRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Links of a product written by SQL (categories, tags, related products, features): recorded by
 * the writers through productLinksWillChange(), put back by the reverter.
 */
final class ProductLinksHistoryTest extends TestCase
{
    private FakeShopObjects $shop;
    private ChangeRecording $recording;
    private InMemoryChangeStore $store;
    private ChangeReverter $reverter;

    protected function setUp(): void
    {
        $this->shop = new FakeShopObjects();
        $this->shop->productNames[7] = 'Pull';
        $this->recording = new ChangeRecording('product_update', 1, 1, $this->shop);
        $this->store = new InMemoryChangeStore();
        $this->reverter = new ChangeReverter($this->store, $this->shop, $this->createStub(ModuleLogger::class));
    }

    protected function tearDown(): void
    {
        ChangeCapture::end($this->recording);
    }

    public function testRecords_LinksReportedTwice_KeepsTheSetBeforeTheFirstWrite(): void
    {
        $this->shop->links[7] = [ProductLinks::CATEGORIES => ['ids' => [2, 5], 'positions' => [2 => 3, 5 => 0]]];

        $this->recording->productLinksWillChange(7, ProductLinks::CATEGORIES);
        $this->shop->links[7][ProductLinks::CATEGORIES] = ['ids' => [2, 5, 9], 'positions' => [2 => 3, 5 => 0, 9 => 4]];
        $this->recording->productLinksWillChange(7, ProductLinks::CATEGORIES);
        $this->shop->links[7][ProductLinks::CATEGORIES] = ['ids' => [2, 9], 'positions' => [2 => 3, 9 => 4]];

        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::PRODUCT_LINKS, $records[0]->operation);
        self::assertSame('Product', $records[0]->objectType);
        self::assertSame(7, $records[0]->objectId);
        self::assertSame('Pull', $records[0]->label);
        self::assertSame(['ids' => [2, 5], 'positions' => [2 => 3, 5 => 0]], $records[0]->payload['before']);
        self::assertSame([2, 9], $records[0]->payload['after']['ids']);
        self::assertSame(['categories'], $records[0]->changedFields());
        self::assertSame('Product:7:categories', $records[0]->objectRef());
    }

    public function testRecords_SameLinksOrOnlyPositionsMoved_IsDropped(): void
    {
        $this->shop->links[7] = [
            ProductLinks::CATEGORIES => ['ids' => [2, 5], 'positions' => [2 => 3, 5 => 0]],
            ProductLinks::TAGS => ['lang' => [1 => ['laine', 'hiver']]],
        ];
        $this->recording->productLinksWillChange(7, ProductLinks::CATEGORIES);
        $this->recording->productLinksWillChange(7, ProductLinks::TAGS);
        $this->shop->links[7][ProductLinks::CATEGORIES] = ['ids' => [5, 2], 'positions' => [2 => 2, 5 => 0]];
        $this->shop->links[7][ProductLinks::TAGS] = ['lang' => [1 => ['hiver', 'laine', 'laine']]];

        self::assertSame([], $this->recording->records());
    }

    public function testReplaceAccessories_DuringARecordedCall_ReportsTheLinksBeforeWriting(): void
    {
        $this->shop->links[7] = [ProductLinks::ACCESSORIES => ['ids' => [11]]];
        ChangeCapture::begin($this->recording);

        self::assertTrue((new CatalogRepository(new \Db()))->replaceAccessories(7, [12], 1));
        $this->shop->links[7][ProductLinks::ACCESSORIES] = ['ids' => [12]];
        ChangeCapture::end($this->recording);

        $records = $this->recording->records();
        self::assertCount(1, $records);
        self::assertSame(['ids' => [11]], $records[0]->payload['before']);
        self::assertSame(['ids' => [12]], $records[0]->payload['after']);
    }

    public function testRecords_UnknownProductOrKind_IsIgnored(): void
    {
        $this->recording->productLinksWillChange(8, ProductLinks::CATEGORIES);
        $this->shop->links[7] = [];
        $this->recording->productLinksWillChange(7, 'images');
        $this->shop->links[7] = [ProductLinks::ACCESSORIES => ['ids' => [3]]];

        self::assertSame([], $this->recording->records());
    }

    public function testRecords_ProductCreatedByTheCall_KeepsNoLinkRecord(): void
    {
        // Undone by deleting the product, which takes its links with it.
        $this->shop->links[7] = [];
        $product = new \Product();
        $product->id = 7;
        $this->shop->put($product);
        $this->recording->objectCreated($product);
        $this->recording->productLinksWillChange(7, ProductLinks::TAGS);
        $this->shop->links[7][ProductLinks::TAGS] = ['lang' => [1 => ['laine']]];

        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::CREATE, $records[0]->operation);
    }

    public function testRecords_TagsChangedInOneLanguage_ShowOnlyThatLanguage(): void
    {
        $this->shop->links[7] = [ProductLinks::TAGS => ['lang' => [1 => ['laine'], 2 => ['wool']]]];
        $this->recording->productLinksWillChange(7, ProductLinks::TAGS);
        $this->shop->links[7][ProductLinks::TAGS] = ['lang' => [1 => ['laine'], 2 => ['wool', 'winter']]];
        $record = $this->recording->records()[0];

        $preview = $this->reverter->preview($this->store->add(1, [$record]));

        self::assertTrue($preview['can_revert']);
        self::assertSame('restore_links', $preview['objects'][0]['action']);
        self::assertSame([['field' => 'tags', 'id_lang' => 2, 'now' => ['winter', 'wool'], 'restored' => ['wool']]], $preview['objects'][0]['fields']);
    }

    public function testRevert_TagsOfOneLanguage_PutsThemBackAndKeepsTheOthers(): void
    {
        $this->shop->links[7] = [ProductLinks::TAGS => ['lang' => [1 => ['laine'], 2 => ['wool']]]];
        $set = $this->store->add(1, [self::links(ProductLinks::TAGS, ['lang' => [1 => ['laine'], 2 => ['wool']]], ['lang' => [1 => ['laine'], 2 => ['winter']]])]);
        $this->shop->links[7][ProductLinks::TAGS] = ['lang' => [1 => ['laine'], 2 => ['winter']]];

        $this->reverter->revert($set, 1, 5, 1);

        self::assertSame(['lang' => [1 => ['laine'], 2 => ['wool']]], $this->shop->productLinks(7, ProductLinks::TAGS, 1));
    }

    public function testRevert_CategoriesChanged_PutsTheSetBackAndRecordsTheUndo(): void
    {
        $this->shop->links[7] = [ProductLinks::CATEGORIES => ['ids' => [2, 9], 'positions' => [2 => 3, 9 => 4]]];
        $set = $this->store->add(1, [self::links(ProductLinks::CATEGORIES, ['ids' => [2, 5], 'positions' => [2 => 3, 5 => 0]], ['ids' => [2, 9], 'positions' => [2 => 3, 9 => 4]])]);

        $result = $this->reverter->revert($set, 1, 5, 1);

        self::assertSame([2, 5], $this->shop->productLinks(7, ProductLinks::CATEGORIES, 1)['ids']);
        self::assertSame(['7:categories'], $this->shop->restoredLinks);
        $undo = $this->store->sets[(int) $result['revert_change_id']];
        self::assertCount(1, $undo->records);
        self::assertSame(ChangeOperation::PRODUCT_LINKS, $undo->records[0]->operation);
        self::assertSame([2, 9], $undo->records[0]->payload['before']['ids']);
        self::assertSame([2, 5], $undo->records[0]->payload['after']['ids']);
    }

    public function testRevert_TheUndoItself_CanBeUndone(): void
    {
        $this->shop->links[7] = [ProductLinks::ACCESSORIES => ['ids' => [12, 13]]];
        $set = $this->store->add(1, [self::links(ProductLinks::ACCESSORIES, ['ids' => [11]], ['ids' => [12, 13]])]);
        $result = $this->reverter->revert($set, 1, 5, 1);
        self::assertSame([11], $this->shop->productLinks(7, ProductLinks::ACCESSORIES, 1)['ids']);

        $this->reverter->revert($this->store->sets[(int) $result['revert_change_id']], 1, 5, 1);

        self::assertSame([12, 13], $this->shop->productLinks(7, ProductLinks::ACCESSORIES, 1)['ids']);
    }

    public function testRevert_LinksChangedAgainSince_IsRefusedAndChangesNothing(): void
    {
        $this->shop->links[7] = [ProductLinks::ACCESSORIES => ['ids' => [12, 14]]];
        $this->store->later = [4];
        $set = $this->store->add(1, [self::links(ProductLinks::ACCESSORIES, ['ids' => [11]], ['ids' => [12, 13]])]);

        $preview = $this->reverter->preview($set);
        self::assertFalse($preview['can_revert']);
        self::assertSame('changed_since', $preview['blocker']);
        self::assertSame([4], $preview['later_change_ids']);
        self::assertSame(['reason' => 'links_changed_since', 'field' => 'accessories'], $preview['objects'][0]['conflicts'][0]);

        try {
            $this->reverter->revert($set, 1, 5, 1);
            self::fail('The revert should be refused.');
        } catch (RevertFailed $e) {
            self::assertNull($e->partialChangeId);
        }
        self::assertSame([12, 14], $this->shop->productLinks(7, ProductLinks::ACCESSORIES, 1)['ids']);
        self::assertSame([], $this->shop->restoredLinks);
    }

    public function testRevert_CarriersChanged_PutsTheListBackOnTheShopOfTheChange(): void
    {
        // set_carriers gave Home delivery only to a product that had none ticked (every carrier accepted).
        $this->shop->links[7] = [ProductLinks::CARRIERS => ['ids' => []]];
        $this->recording->productLinksWillChange(7, ProductLinks::CARRIERS);
        $this->shop->links[7][ProductLinks::CARRIERS] = ['ids' => [1]];
        $records = $this->recording->records();
        self::assertCount(1, $records);
        self::assertSame(['ids' => []], $records[0]->payload['before']);
        self::assertSame(['ids' => [1]], $records[0]->payload['after']);
        self::assertSame('Product:7:carriers', $records[0]->objectRef());

        $this->reverter->revert($this->store->add(1, $records), 1, 5, 1);

        self::assertSame(['ids' => []], $this->shop->productLinks(7, ProductLinks::CARRIERS, 1));
        self::assertSame(['7:carriers'], $this->shop->restoredLinks);
    }

    public function testPreview_CarriersOfAProductOfSeveralShops_OnlyNeedTheShopOfTheChange(): void
    {
        $this->shop->links[7] = [
            ProductLinks::CARRIERS => ['ids' => [1, 2]],
            ProductLinks::CATEGORIES => ['ids' => [2, 9]],
        ];
        $this->shop->shops['Product:7'] = [1, 2];
        $this->shop->managedShopIds = [1];

        $carriers = $this->reverter->preview($this->store->add(1, [self::links(ProductLinks::CARRIERS, ['ids' => [1]], ['ids' => [1, 2]])]), 5);
        // Categories are shared by every shop of the product: shop 2 is needed too.
        $categories = $this->reverter->preview($this->store->add(1, [self::links(ProductLinks::CATEGORIES, ['ids' => [2]], ['ids' => [2, 9]])]), 5);

        self::assertTrue($carriers['can_revert']);
        self::assertSame([['field' => 'carriers', 'id_lang' => null, 'now' => [1, 2], 'restored' => [1]]], $carriers['objects'][0]['fields']);
        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $categories['blocker']);
    }

    public function testPreview_CarrierDeletedSince_IsRefused(): void
    {
        $this->shop->links[7] = [ProductLinks::CARRIERS => ['ids' => []]];
        $this->shop->missingTargets = [2];
        $set = $this->store->add(1, [self::links(ProductLinks::CARRIERS, ['ids' => [2]], ['ids' => []])]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame(['reason' => 'link_target_deleted', 'field' => 'carriers', 'ids' => [2]], $preview['objects'][0]['conflicts'][0]);
    }

    public function testPreview_CategoryDeletedSince_IsRefused(): void
    {
        $this->shop->links[7] = [ProductLinks::CATEGORIES => ['ids' => [2]]];
        $this->shop->missingTargets = [5];
        $set = $this->store->add(1, [self::links(ProductLinks::CATEGORIES, ['ids' => [2, 5]], ['ids' => [2]])]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame(['reason' => 'link_target_deleted', 'field' => 'categories', 'ids' => [5]], $preview['objects'][0]['conflicts'][0]);
    }

    public function testPreview_ProductDeletedSince_IsRefused(): void
    {
        $set = $this->store->add(1, [self::links(ProductLinks::TAGS, ['lang' => []], ['lang' => [1 => ['laine']]])]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame('deleted_since', $preview['objects'][0]['conflicts'][0]['reason']);
    }

    public function testRevert_CustomFeatureValueDeletedByTheChange_IsCreatedAgainWithItsTexts(): void
    {
        $before = ['values' => [3 => [31], 4 => [41]], 'custom' => [41 => [1 => '120 cm', 2 => '47 in']]];
        $after = ['values' => [3 => [31], 4 => [42]], 'custom' => []];
        $this->shop->links[7] = [ProductLinks::FEATURES => $after];
        $set = $this->store->add(1, [self::links(ProductLinks::FEATURES, $before, $after)]);

        $preview = $this->reverter->preview($set);
        self::assertSame([['field' => 'features', 'id_lang' => null, 'id_feature' => 4, 'now' => [42], 'restored' => ['custom: 120 cm']]], $preview['objects'][0]['fields']);

        $this->reverter->revert($set, 1, 5, 1);

        $links = $this->shop->productLinks(7, ProductLinks::FEATURES, 1);
        self::assertSame([3 => [31], 4 => [900]], $links['values']);
        self::assertSame([900 => [1 => '120 cm', 2 => '47 in']], $links['custom']);
    }

    public function testFeatureWrites_CustomValueStillThere_IsKeptAndOtherFeaturesUntouched(): void
    {
        $current = ['values' => [3 => [31], 4 => [41, 43]], 'custom' => [41 => [1 => 'A']]];
        $wanted = ['values' => [3 => [31], 4 => [41]], 'custom' => [41 => [1 => 'A']]];

        self::assertSame([4 => [41]], ProductLinks::featureWrites($current, $wanted));
    }

    public function testRecords_OverTheObjectLimit_AreTruncated(): void
    {
        for ($id = 1; $id <= ChangeRecording::MAX_OBJECTS + 5; ++$id) {
            $this->shop->links[$id] = [ProductLinks::CATEGORIES => ['ids' => [2]]];
            $this->recording->productLinksWillChange($id, ProductLinks::CATEGORIES);
            $this->shop->links[$id][ProductLinks::CATEGORIES] = ['ids' => [2, 9]];
        }

        self::assertTrue($this->recording->isTruncated());
        self::assertCount(ChangeRecording::MAX_OBJECTS, $this->recording->records());
    }

    public function testObjectIdWillChange_FieldWrittenBySql_IsRecordedAsAnUpdate(): void
    {
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90', '1'));
        $this->recording->objectIdWillChange('HistoryTestProduct', 7);
        $this->shop->put(FakeShopObjects::product(7, 'Pull', '19.90', '0'));

        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(ChangeOperation::UPDATE, $records[0]->operation);
        self::assertSame(['active' => ['before' => '1', 'after' => '0']], $records[0]->payload['fields']);
    }

    public function testRecords_CombinationImages_ShowOneChangePerCombination(): void
    {
        $this->shop->links[7] = [ProductLinks::COMBINATION_IMAGES => ['images' => [46 => [91, 90], 47 => [90]]]];
        $this->recording->productLinksWillChange(7, ProductLinks::COMBINATION_IMAGES);
        $this->shop->links[7][ProductLinks::COMBINATION_IMAGES] = ['images' => [46 => [90, 91], 47 => [], 48 => [92]]];
        $record = $this->recording->records()[0];

        self::assertSame(['images' => [46 => [90, 91], 47 => [90]]], $record->payload['before']);
        self::assertSame(['images' => [46 => [90, 91], 48 => [92]]], $record->payload['after']);
        $preview = $this->reverter->preview($this->store->add(1, [$record]));
        self::assertTrue($preview['can_revert']);
        self::assertSame([
            ['field' => 'combination_images', 'id_lang' => null, 'id_combination' => 47, 'now' => [], 'restored' => [90]],
            ['field' => 'combination_images', 'id_lang' => null, 'id_combination' => 48, 'now' => [92], 'restored' => []],
        ], $preview['objects'][0]['fields']);
    }

    public function testPreview_CombinationImageDeletedSince_IsRefused(): void
    {
        $this->shop->links[7] = [ProductLinks::COMBINATION_IMAGES => ['images' => [46 => [91]]]];
        $this->shop->missingTargets = [90];
        $set = $this->store->add(1, [self::links(ProductLinks::COMBINATION_IMAGES, ['images' => [46 => [90]]], ['images' => [46 => [91]]])]);

        $preview = $this->reverter->preview($set);

        self::assertFalse($preview['can_revert']);
        self::assertSame(['reason' => 'link_target_deleted', 'field' => 'combination_images', 'ids' => [90]], $preview['objects'][0]['conflicts'][0]);
    }

    public function testCombinationImageWrites_OnlyTheCombinationsThatDiffer(): void
    {
        $writes = ProductLinks::combinationImageWrites(
            ['images' => [46 => [90, 91], 47 => [90], 48 => [92]]],
            ['images' => [46 => [91, 90], 47 => [91], 49 => [90]]]
        );

        self::assertSame([47 => [91], 48 => [], 49 => [90]], $writes);
        self::assertSame([90, 91, 92], ProductLinks::targets(ProductLinks::COMBINATION_IMAGES, ['images' => [46 => [92, 90], 47 => [90, 91]]]));
    }

    public function testPayload_CombinationImagesThroughTheStoreCodec_CompareEqual(): void
    {
        $links = ['images' => [47 => [91], 46 => [90, 91]]];
        $decoded = ChangeStore::decode(ChangeStore::encode(['before' => ProductLinks::normalize(ProductLinks::COMBINATION_IMAGES, $links)]));

        self::assertIsArray($decoded);
        self::assertTrue(ProductLinks::equals(ProductLinks::COMBINATION_IMAGES, $links, $decoded['before']));
    }

    public function testPayload_ThroughTheStoreCodec_ComparesEqual(): void
    {
        $links = ['values' => [4 => [41, 40]], 'custom' => [41 => [2 => 'B', 1 => 'A']]];
        $decoded = ChangeStore::decode(ChangeStore::encode(['before' => ProductLinks::normalize(ProductLinks::FEATURES, $links)]));

        self::assertIsArray($decoded);
        self::assertTrue(ProductLinks::equals(ProductLinks::FEATURES, $links, $decoded['before']));
    }

    public function testRecords_OutOfStockBehaviourChangedOnEveryLine_ShowsItOnceByName(): void
    {
        $this->shop->links[7] = [ProductLinks::OUT_OF_STOCK => ['lines' => [0 => 2, 3 => 2, 4 => 2]]];
        $this->recording->productLinksWillChange(7, ProductLinks::OUT_OF_STOCK);
        $this->shop->links[7][ProductLinks::OUT_OF_STOCK] = ['lines' => [0 => 1, 3 => 1, 4 => 1]];
        $record = $this->recording->records()[0];

        $preview = $this->reverter->preview($this->store->add(1, [$record]));

        self::assertSame(['out_of_stock'], $record->changedFields());
        self::assertTrue($preview['can_revert']);
        self::assertSame([['field' => 'out_of_stock', 'id_lang' => null, 'now' => ['allow'], 'restored' => ['default']]], $preview['objects'][0]['fields']);
    }

    public function testRecords_OutOfStockBehaviourThatDifferedByCombination_ShowsEachLine(): void
    {
        $this->shop->links[7] = [ProductLinks::OUT_OF_STOCK => ['lines' => [0 => 2, 3 => 0, 4 => 1]]];
        $this->recording->productLinksWillChange(7, ProductLinks::OUT_OF_STOCK);
        $this->shop->links[7][ProductLinks::OUT_OF_STOCK] = ['lines' => [0 => 1, 3 => 1, 4 => 1]];

        $preview = $this->reverter->preview($this->store->add(1, $this->recording->records()));

        self::assertSame([
            ['field' => 'out_of_stock', 'id_lang' => null, 'id_combination' => 0, 'now' => ['allow'], 'restored' => ['default']],
            ['field' => 'out_of_stock', 'id_lang' => null, 'id_combination' => 3, 'now' => ['allow'], 'restored' => ['deny']],
        ], $preview['objects'][0]['fields']);
    }

    public function testRevert_OutOfStockBehaviour_PutsEachLineBackWithoutCreatingAny(): void
    {
        // The change created the line of combination 5 (it had none): the undo leaves it, never deletes or creates a line.
        $this->shop->links[7] = [ProductLinks::OUT_OF_STOCK => ['lines' => [0 => 1, 3 => 1, 5 => 1]]];
        $set = $this->store->add(1, [self::links(ProductLinks::OUT_OF_STOCK, ['lines' => [0 => 2, 3 => 0]], ['lines' => [0 => 1, 3 => 1, 5 => 1]])]);

        $this->reverter->revert($set, 1, 5, 1);

        self::assertSame(['lines' => [0 => 2, 3 => 0, 5 => 1]], ProductLinks::normalize(ProductLinks::OUT_OF_STOCK, $this->shop->productLinks(7, ProductLinks::OUT_OF_STOCK, 1) ?? []));
    }

    public function testRevert_OlderOutOfStockRecord_PutsItsValueBackOnEveryLine(): void
    {
        // Older records kept the product's own line only, as ['value' => ...]; their write had set every line.
        $this->shop->links[7] = [ProductLinks::OUT_OF_STOCK => ['lines' => [0 => 0, 3 => 0]]];
        $set = $this->store->add(1, [self::links(ProductLinks::OUT_OF_STOCK, ['value' => 1], ['value' => 0])]);

        $preview = $this->reverter->preview($set);
        $this->reverter->revert($set, 1, 5, 1);

        self::assertTrue($preview['can_revert']);
        self::assertSame([['field' => 'out_of_stock', 'id_lang' => null, 'now' => ['deny'], 'restored' => ['allow']]], $preview['objects'][0]['fields']);
        self::assertSame(['lines' => [0 => 1, 3 => 1]], ProductLinks::normalize(ProductLinks::OUT_OF_STOCK, $this->shop->productLinks(7, ProductLinks::OUT_OF_STOCK, 1) ?? []));
    }

    public function testRecords_OutOfStockSetToTheSameValue_IsDropped(): void
    {
        $this->shop->links[7] = [ProductLinks::OUT_OF_STOCK => ['lines' => ['0' => '1', '3' => '1']]];
        $this->recording->productLinksWillChange(7, ProductLinks::OUT_OF_STOCK);
        $this->shop->links[7][ProductLinks::OUT_OF_STOCK] = ['lines' => [0 => 1, 3 => 1]];

        self::assertSame([], $this->recording->records());
    }

    public function testNormalize_OutOfStock_ReadsLinesAndOlderRecords(): void
    {
        self::assertSame(['lines' => []], ProductLinks::normalize(ProductLinks::OUT_OF_STOCK, []));
        self::assertSame(['lines' => [0 => 0, 4 => 2]], ProductLinks::normalize(ProductLinks::OUT_OF_STOCK, ['lines' => ['4' => 7, '0' => '0']]));
        self::assertSame(['lines' => [0 => 2], 'all_lines' => true], ProductLinks::normalize(ProductLinks::OUT_OF_STOCK, ['value' => 7]));
        self::assertSame(['lines' => [0 => 0], 'all_lines' => true], ProductLinks::normalize(ProductLinks::OUT_OF_STOCK, ['value' => '0']));
        self::assertSame(['lines' => [0 => 1], 'all_lines' => true], ProductLinks::normalize(ProductLinks::OUT_OF_STOCK, ['lines' => [0 => 1], 'all_lines' => true]));
        self::assertSame([], ProductLinks::targets(ProductLinks::OUT_OF_STOCK, ['lines' => [0 => 1]]));
    }

    public function testOutOfStockWrites_OnlyExistingLinesThatDiffer(): void
    {
        self::assertSame([3 => 0], ProductLinks::outOfStockWrites(['lines' => [0 => 2, 3 => 1, 6 => 1]], ['lines' => [0 => 2, 3 => 0, 5 => 0]]));
        self::assertSame([0 => 1, 6 => 1], ProductLinks::outOfStockWrites(['lines' => [0 => 0, 3 => 1, 6 => 0]], ['value' => 1]));
        self::assertSame([], ProductLinks::outOfStockWrites(['lines' => []], ['lines' => [0 => 1]]));
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function testRecords_ShopsChanged_ComparesTheListNotTheDefaultShop(): void
    {
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [2], 'default' => 2]];
        $this->recording->productLinksWillChange(7, ProductLinks::SHOPS);
        $this->shop->links[7][ProductLinks::SHOPS] = ['ids' => [1, 2], 'default' => 2];
        $records = $this->recording->records();

        self::assertCount(1, $records);
        self::assertSame(['ids' => [2], 'default' => 2], $records[0]->payload['before']);
        self::assertSame('Product:7:shops', $records[0]->objectRef());
        self::assertTrue(ProductLinks::equals(ProductLinks::SHOPS, ['ids' => [1, 2], 'default' => 1], ['ids' => [1, 2], 'default' => 2]));
    }

    public function testShopWrites_CurrentAndWantedShops_ListsTheShopsToTakeTheProductOffAndToAddItTo(): void
    {
        self::assertSame(['remove' => [3], 'add' => [1]], ProductLinks::shopWrites(['ids' => [2, 3], 'default' => 2], ['ids' => [1, 2], 'default' => 2]));
        self::assertSame(['remove' => [], 'add' => []], ProductLinks::shopWrites(['ids' => [1, 2]], ['ids' => [2, 1]]));
    }

    public function testPreview_ProductAddedToThisShop_OnlyNeedsThisShop(): void
    {
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [1, 2], 'default' => 2]];
        $this->shop->shops['Product:7'] = [1, 2];
        $this->shop->managedShopIds = [1];

        $preview = $this->reverter->preview($this->store->add(1, [self::links(ProductLinks::SHOPS, ['ids' => [2], 'default' => 2], ['ids' => [1, 2], 'default' => 2])]), 5);

        self::assertTrue($preview['can_revert']);
        self::assertSame([['field' => 'shops', 'id_lang' => null, 'now' => [1, 2], 'restored' => [2]]], $preview['objects'][0]['fields']);
        self::assertSame([], $preview['objects'][0]['not_restored']);
    }

    public function testPreview_ProductTakenOffThisShop_NeedsItsDefaultShopToo(): void
    {
        // Taken off shop 1, the shop of the change: the undo adds it back with the values of shop 2.
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [2], 'default' => 2]];
        $this->shop->shops['Product:7'] = [2];
        $record = self::links(ProductLinks::SHOPS, ['ids' => [1, 2], 'default' => 2], ['ids' => [2], 'default' => 2]);

        $this->shop->managedShopIds = [1];
        $refused = $this->reverter->preview($this->store->add(1, [$record]), 5);
        $this->shop->managedShopIds = [1, 2];
        $allowed = $this->reverter->preview($this->store->add(2, [$record]), 5);

        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $refused['blocker']);
        self::assertTrue($allowed['can_revert']);
        self::assertSame([], $allowed['objects'][0]['conflicts']);
        self::assertSame([ChangeReverter::NOT_RESTORED_SHOP_VALUES], $allowed['objects'][0]['not_restored']);
    }

    public function testPreview_ShopToTakeTheProductOffIsItsDefaultShopSince_IsRefused(): void
    {
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [1, 2], 'default' => 1]];
        $this->shop->shops['Product:7'] = [1, 2];

        $preview = $this->reverter->preview($this->store->add(1, [self::links(ProductLinks::SHOPS, ['ids' => [2], 'default' => 2], ['ids' => [1, 2], 'default' => 2])]), 5);

        self::assertFalse($preview['can_revert']);
        self::assertSame([['reason' => ChangeReverter::CONFLICT_DEFAULT_SHOP, 'field' => 'shops']], $preview['objects'][0]['conflicts']);
    }

    /**
     * Thrown halfway, the records undone before it (categories, combinations) would stay undone.
     *
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function removalsRefusedSince(): iterable
    {
        yield 'multistore off' => [ProductShopPlan::SKIP_MULTISTORE_OFF, ChangeReverter::CONFLICT_MULTISTORE_OFF];
        yield 'advanced stock management' => [ProductShopPlan::SKIP_ADVANCED_STOCK, ChangeReverter::CONFLICT_ADVANCED_STOCK];
    }

    #[DataProvider('removalsRefusedSince')]
    public function testPreview_ShopToTakeTheProductOffRefusedSince_IsRefused(string $refusal, string $reason): void
    {
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [1, 2], 'default' => 2]];
        $this->shop->shops['Product:7'] = [1, 2];
        $this->shop->removalRefusals = [1 => $refusal];

        $preview = $this->reverter->preview($this->store->add(1, [self::links(ProductLinks::SHOPS, ['ids' => [2], 'default' => 2], ['ids' => [1, 2], 'default' => 2])]), 5);

        self::assertFalse($preview['can_revert']);
        self::assertSame([['reason' => $reason, 'field' => 'shops']], $preview['objects'][0]['conflicts']);
    }

    public function testPreview_LastShopRefusal_IsNoConflict(): void
    {
        // The undo adds the product back to shop 1 before it takes it off shop 2.
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [2], 'default' => 1]];
        $this->shop->shops['Product:7'] = [2];
        $this->shop->removalRefusals = [2 => ProductShopPlan::SKIP_LAST_SHOP];

        $preview = $this->reverter->preview($this->store->add(1, [self::links(ProductLinks::SHOPS, ['ids' => [1], 'default' => 1], ['ids' => [2], 'default' => 1])]), 5);

        self::assertSame([], $preview['objects'][0]['conflicts']);
    }

    public function testPreview_DefaultShopNoLongerOnTheProduct_NeedsTheShopItsValuesComeFrom(): void
    {
        // Taken off shop 1, its default shop 3 without its product_shop row: the undo copies the values of shop 2.
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [2, 4], 'default' => 3]];
        $this->shop->shops['Product:7'] = [2, 4];
        $record = self::links(ProductLinks::SHOPS, ['ids' => [1, 2, 4], 'default' => 3], ['ids' => [2, 4], 'default' => 3]);

        $this->shop->managedShopIds = [1, 3];
        $refused = $this->reverter->preview($this->store->add(1, [$record]), 5);
        $this->shop->managedShopIds = [1, 2];
        $allowed = $this->reverter->preview($this->store->add(2, [$record]), 5);

        self::assertSame(ChangeReverter::BLOCKER_SHOPS, $refused['blocker']);
        self::assertTrue($allowed['can_revert']);
    }

    public function testShopSource_DefaultShopWhileTheProductIsOnIt_ElseItsFirstShop(): void
    {
        self::assertSame(2, ProductLinks::shopSource(['ids' => [1, 2], 'default' => 2]));
        self::assertSame(2, ProductLinks::shopSource(['ids' => [3, 2], 'default' => 1]));
        self::assertSame(0, ProductLinks::shopSource(['ids' => [], 'default' => 1]));
    }

    public function testPreview_ShopDeletedSince_IsRefused(): void
    {
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [2], 'default' => 2]];
        $this->shop->missingTargets = [1];

        $preview = $this->reverter->preview($this->store->add(1, [self::links(ProductLinks::SHOPS, ['ids' => [1, 2], 'default' => 2], ['ids' => [2], 'default' => 2])]));

        self::assertFalse($preview['can_revert']);
        self::assertSame(['reason' => 'link_target_deleted', 'field' => 'shops', 'ids' => [1]], $preview['objects'][0]['conflicts'][0]);
    }

    public function testRevert_ShopsChanged_PutsTheListBack(): void
    {
        $this->shop->links[7] = [ProductLinks::SHOPS => ['ids' => [1, 2], 'default' => 2]];
        $this->shop->shops['Product:7'] = [1, 2];

        $this->reverter->revert($this->store->add(1, [self::links(ProductLinks::SHOPS, ['ids' => [2], 'default' => 2], ['ids' => [1, 2], 'default' => 2])]), 5, null, 1);

        self::assertSame(['7:shops'], $this->shop->restoredLinks);
        self::assertSame([2], $this->shop->productLinks(7, ProductLinks::SHOPS, 1)['ids']);
    }

    private static function links(string $kind, array $before, array $after): ChangeRecord
    {
        return new ChangeRecord(ChangeOperation::PRODUCT_LINKS, 'Product', 7, 'Pull', [
            'kind' => $kind,
            'id_lang' => 1,
            'before' => ProductLinks::normalize($kind, $before),
            'after' => ProductLinks::normalize($kind, $after),
        ]);
    }
}
