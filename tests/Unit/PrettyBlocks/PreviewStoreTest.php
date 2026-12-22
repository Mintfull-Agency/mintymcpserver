<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\PrettyBlocks;

use Mintfull\MintyMcpServer\PrettyBlocks\PreviewStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Drafts of connection 7 on shop 1, at 12:00.
 */
final class PreviewStoreTest extends TestCase
{
    private const NOW = '2026-12-22 12:00:00';
    private const KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        \Db::$instance = new \Db();
    }

    protected function tearDown(): void
    {
        \Db::$instance = null;
    }

    public function testSave_StoresTheHashOfTheKeyForOneHour(): void
    {
        $saved = $this->store()->save(1, 2, 3, 7, 'displayHome', [['code' => 'minty_hero']]);

        $row = \Db::getInstance()->inserted[0];
        self::assertSame(PreviewStore::TABLE, $row['table']);
        self::assertMatchesRegularExpression('~^[a-f0-9]{48}$~', $saved['key']);
        self::assertSame(hash('sha256', $saved['key']), $row['data']['key_hash']);
        self::assertNotContains($saved['key'], $row['data']);
        self::assertSame('2026-12-22 13:00:00', $row['data']['expires_at']);
        self::assertStringStartsWith(PreviewStore::reference($saved['key']), $row['data']['key_hash']);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function draftsBefore(): iterable
    {
        yield 'none' => [0, 1];
        yield 'one below the limit' => [19, 20];
        yield 'at the limit' => [20, 20];
        yield 'far above' => [25, 20];
    }

    #[DataProvider('draftsBefore')]
    public function testSave_KeepsTheTwentyNewestDraftsOfTheConnection(int $before, int $after): void
    {
        $db = $this->table($before);

        $this->store()->save(1, 1, 3, 7, 'displayHome', []);

        self::assertCount($after, $db->ids);
        self::assertSame(range($before + 1, $before + 2 - $after), $db->ids);
    }

    public function testSave_PurgesTheExpiredDraftsAndOnlyThoseOfTheConnection(): void
    {
        $db = $this->table(20);

        $this->store()->save(1, 1, 3, 7, 'displayHome', []);

        self::assertSame([
            'DELETE ' . PreviewStore::TABLE . ' WHERE `expires_at` <= "' . self::NOW . '"',
            'DELETE ' . PreviewStore::TABLE . ' WHERE `id_mintymcpserver_token` = 7 AND `id_pb_preview` < 2',
        ], array_values(array_filter($db->queries, static fn (string $sql): bool => str_starts_with($sql, 'DELETE'))));
    }

    public function testFind_KnownKey_ReturnsTheDraft(): void
    {
        \Db::getInstance()->row = self::row();

        $draft = $this->store()->find(self::KEY, 1);

        self::assertNotNull($draft);
        self::assertSame([1, 2, 7, 'displayHome', [['code' => 'minty_hero']]], [$draft['id_shop'], $draft['id_lang'], $draft['id_token'], $draft['zone'], $draft['blocks']]);
        self::assertStringContainsString(hash('sha256', self::KEY), \Db::getInstance()->queries[0]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|false, int, bool}>
     */
    public static function drafts(): iterable
    {
        yield 'unknown key' => [false, 1, false];
        yield 'key of another shop' => [self::row(), 2, false];
        yield 'expires in one second' => [self::row(['expires_at' => '2026-12-22 12:00:01']), 1, true];
        yield 'expires now' => [self::row(['expires_at' => self::NOW]), 1, false];
        yield 'expired' => [self::row(['expires_at' => '2026-12-22 11:59:59']), 1, false];
        yield 'broken JSON' => [self::row(['blocks' => '[{']), 1, false];
        yield 'not a list of blocks' => [self::row(['blocks' => '{"a":1}']), 1, false];
    }

    /**
     * @param array<string, mixed>|false $row
     */
    #[DataProvider('drafts')]
    public function testFind_OpensOnlyALiveDraftOfTheShop(array|false $row, int $idShop, bool $found): void
    {
        \Db::getInstance()->row = $row;

        self::assertSame($found, null !== $this->store()->find(self::KEY, $idShop));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'too short' => [substr(self::KEY, 1)];
        yield 'too long' => [self::KEY . 'a'];
        yield 'upper case' => [strtoupper(self::KEY)];
        yield 'SQL' => ['" OR 1=1 -- '];
        yield 'reference of a draft' => [PreviewStore::reference(self::KEY)];
    }

    #[DataProvider('malformedKeys')]
    public function testFind_MalformedKey_NeverReachesTheDatabase(string $key): void
    {
        \Db::getInstance()->row = self::row();

        self::assertNull($this->store()->find($key, 1));
        self::assertSame([], \Db::getInstance()->queries);
    }

    private function store(): PreviewStore
    {
        return new PreviewStore(static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::NOW));
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private static function row(array $values = []): array
    {
        return $values + [
            'id_shop' => '1', 'id_lang' => '2', 'id_mintymcpserver_token' => '7', 'zone_name' => 'displayHome',
            'blocks' => '[{"code":"minty_hero"}]', 'expires_at' => '2026-12-22 12:30:00',
        ];
    }

    /**
     * A table that holds that many live drafts of the connection, ids 1 to $count, and applies the queries.
     */
    private function table(int $count): \Db
    {
        return \Db::$instance = new class (0 === $count ? [] : range($count, 1)) extends \Db {
            /**
             * @param list<int> $ids newest first
             */
            public function __construct(public array $ids)
            {
            }

            public function executeS(string $sql, bool $array = true, bool $useCache = true): array
            {
                TestCase::assertSame(1, preg_match('~ORDER BY `id_pb_preview` DESC LIMIT (\d+)$~', $sql, $limit));

                return array_map(static fn (int $id): array => ['id_pb_preview' => (string) $id], array_slice($this->ids, 0, (int) $limit[1]));
            }

            public function delete(string $table, string $where = '', int $limit = 0, bool $useCache = true, bool $addPrefix = true): bool
            {
                if (1 === preg_match('~`id_pb_preview` < (\d+)$~', $where, $before)) {
                    $this->ids = array_values(array_filter($this->ids, static fn (int $id): bool => $id >= (int) $before[1]));
                }

                return parent::delete($table, $where);
            }

            public function insert(string $table, array $data, bool $nullValues = false, bool $useCache = true, int $type = self::INSERT, bool $addPrefix = true): bool
            {
                array_unshift($this->ids, ([] === $this->ids ? 0 : $this->ids[0]) + 1);

                return parent::insert($table, $data);
            }
        };
    }
}
