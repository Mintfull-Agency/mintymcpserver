<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeOperation;
use Mintfull\MintyMcpServer\History\ChangeRecord;
use Mintfull\MintyMcpServer\History\ChangeReverter;
use Mintfull\MintyMcpServer\History\ChangeSet;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

final class ChangeStoreOutlineTest extends TestCase
{
    public function testOutline_LongDescription_IsCutWhileFieldNamesAndNumbersStay(): void
    {
        $diff = [
            'fields' => ['price' => ['before' => '10', 'after' => '12']],
            'lang' => ['description' => [1 => ['before' => str_repeat('a', 500_000), 'after' => str_repeat('b', 480_000)]]],
        ];

        $outline = ChangeStore::outline($diff + ['delta' => -5]);
        $record = new ChangeRecord(ChangeOperation::UPDATE, 'Product', 7, 'Pull', $outline);

        self::assertSame(['price', 'description'], $record->changedFields());
        self::assertSame(['before' => '10', 'after' => '12'], $outline['fields']['price']);
        self::assertSame(121, mb_strlen($outline['lang']['description'][1]['before']));
        self::assertStringEndsWith('…', $outline['lang']['description'][1]['after']);
        self::assertSame(-5, $outline['delta']);
    }

    public function testPreview_SetLoadedAsAnOutline_IsRefused(): void
    {
        $set = new ChangeSet(1, 1, 1, 'Jane Doe', null, '', 'product_update', ChangeSet::STATUS_DONE, null, 0, null, null, '2026-11-21 10:00:00', [], true);
        $reverter = new ChangeReverter(new InMemoryChangeStore(), new FakeShopObjects(), $this->createStub(ModuleLogger::class));

        $this->expectException(\LogicException::class);
        $reverter->preview($set);
    }

    public function testSave_SetOverTheBudget_IsListedWithoutAnyPayload(): void
    {
        // 70 descriptions of 950 KB: about 66 MB of JSON, over what one request can load back.
        $big = str_repeat('Coton bio, coupe ajustée. ', 36_500);
        $records = [];
        for ($i = 1; $i <= 70; ++$i) {
            $records[] = new ChangeRecord(ChangeOperation::UPDATE, 'Product', $i, 'P' . $i, ['fields' => [], 'lang' => ['description' => [1 => ['before' => '', 'after' => $big]]]]);
        }
        $db = new \Db();

        (new ChangeStore($db))->save(1, 1, null, 'catalog_update_product_texts', ChangeSet::STATUS_DONE, $records, null);

        $set = $db->inserted[0]['data'];
        $rows = array_merge(...array_map(static fn (array $insert): array => $insert['data'], array_slice($db->inserted, 1)));
        self::assertSame(ChangeSet::NOTE_TOO_LARGE, $set['note']);
        self::assertCount(70, $rows);
        self::assertSame([''], array_values(array_unique(array_column($rows, 'payload'))));
    }

    public function testSave_SetWithinTheBudget_KeepsItsPayloads(): void
    {
        $db = new \Db();
        $record = new ChangeRecord(ChangeOperation::UPDATE, 'Product', 7, 'Pull', ['fields' => ['price' => ['before' => '10', 'after' => '12']], 'lang' => []]);

        (new ChangeStore($db))->save(1, 1, null, 'product_update', ChangeSet::STATUS_DONE, [$record], null);

        self::assertNull($db->inserted[0]['data']['note']);
        self::assertSame(['fields' => ['price' => ['before' => '10', 'after' => '12']], 'lang' => []], ChangeStore::decode($db->inserted[1]['data'][0]['payload']));
    }

    public function testSave_WriteBatchOrUndo_DropsNoVersion(): void
    {
        $db = new \Db();
        $store = new ChangeStore($db);
        $record = new ChangeRecord(ChangeOperation::UPDATE, 'Product', 7, 'Pull', ['fields' => ['price' => ['before' => '10', 'after' => '12']], 'lang' => []]);
        $counts = static fn (): int => count(array_filter($db->queries, static fn (string $sql): bool => str_contains($sql, 'HAVING COUNT(*) > ' . ChangeStore::KEEP_PER_OBJECT)));

        $store->keepAllVersions(true);
        $store->save(1, 1, null, 'product_update', ChangeSet::STATUS_DONE, [$record], null);
        $store->keepAllVersions(false);
        self::assertSame(0, $counts(), 'An item of a batch.');

        $store->save(1, 1, null, 'change_revert', ChangeSet::STATUS_DONE, [$record], null, 5, true);
        self::assertSame(0, $counts(), 'An undo: the older changes of its batch are still to be undone.');

        $store->save(1, 1, null, 'product_update', ChangeSet::STATUS_DONE, [$record], null);
        self::assertSame(1, $counts(), 'A change of its own.');
    }

    public function testPage_ListedSets_AreOutlines(): void
    {
        $db = new \Db();
        $db->value = 1;
        // The stub answers every query with these rows: the set row and its change row at once.
        $db->rows = [[
            'id_change_set' => '5', 'id_shop' => '1', 'id_employee' => '1', 'employee_name' => 'Jane Doe', 'id_mintymcpserver_token' => null,
            'token_name' => '', 'tool' => 'catalog_update_product_texts', 'status' => 'done', 'note' => null, 'object_count' => '1',
            'reverts_change_set' => null, 'reverted_by_change_set' => null, 'date_add' => '2026-11-21 10:00:00',
            'operation' => 'update', 'object_type' => 'Product', 'object_id' => '7', 'label' => 'Pull', 'owner_ref' => '', 'former_owner_ref' => '',
            'payload' => ChangeStore::encode(['fields' => [], 'lang' => ['description' => [1 => ['before' => str_repeat('a', 5000), 'after' => 'b']]]]),
        ]];

        $sets = (new ChangeStore($db))->page(1, null, null, 1, 10)['sets'];

        self::assertTrue($sets[0]->outline);
        self::assertSame(['description'], $sets[0]->records[0]->changedFields());
        self::assertSame(121, mb_strlen($sets[0]->records[0]->payload['lang']['description'][1]['before']));
    }

    public function testOutline_ThousandsOfShortLinkValues_AreShortenedWhileTheKindStays(): void
    {
        // A product with 15 000 one-letter custom feature values: 1 MB of JSON, 10 MB decoded.
        $ids = range(1001, 16_000);
        $links = ['values' => [3 => $ids], 'custom' => array_fill_keys($ids, [1 => 'a'])];
        $payload = ['kind' => 'features', 'id_lang' => 1, 'before' => $links, 'after' => $links];

        $outline = ChangeStore::outline($payload);
        $record = new ChangeRecord(ChangeOperation::PRODUCT_LINKS, 'Product', 7, 'Pull', $outline);

        self::assertSame('features', $record->linkKind());
        self::assertCount(20, $outline['before']['custom']);
        self::assertCount(20, $outline['after']['values'][3]);
        self::assertLessThan(10_000, strlen((string) json_encode($outline)));
    }

    public function testRevert_SetLoadedAsAnOutline_IsRefused(): void
    {
        $set = new ChangeSet(1, 1, 1, 'Jane Doe', null, '', 'product_update', ChangeSet::STATUS_DONE, null, 0, null, null, '2026-11-21 10:00:00', [], true);
        $reverter = new ChangeReverter(new InMemoryChangeStore(), new FakeShopObjects(), $this->createStub(ModuleLogger::class));

        $this->expectException(\LogicException::class);
        $reverter->revert($set, 1, null, 1);
    }
}
