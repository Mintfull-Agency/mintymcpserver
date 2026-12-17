<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\PriceRuleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PriceRuleRepositoryTest extends TestCase
{
    private const CATEGORY = ['type' => 'category', 'id' => 4];
    private const ATTRIBUTE = ['type' => 'attribute', 'id' => 7];

    /**
     * @return iterable<string, array{list<list<array{type: string, id: int}>>, string}>
     */
    public static function fixedPriceProvider(): iterable
    {
        yield 'whole catalog: the impact is added' => [[], 'GREATEST((15.000000 + IFNULL(pas.`price`, 0)) * 1.000000'];
        yield 'category: the impact is added' => [[[self::CATEGORY]], 'GREATEST((15.000000 + IFNULL(pas.`price`, 0)) * 1.000000'];
        yield 'attribute: the price of the combination' => [[[self::CATEGORY, self::ATTRIBUTE]], 'GREATEST(15.000000 * 1.000000'];
        yield 'both kinds: the lower one' => [[[self::CATEGORY], [self::ATTRIBUTE]], 'GREATEST(LEAST(15.000000, (15.000000 + IFNULL(pas.`price`, 0))) * 1.000000'];
    }

    /**
     * @param list<list<array{type: string, id: int}>> $conditions
     */
    #[DataProvider('fixedPriceProvider')]
    public function testHighestDiscount_FixedPrice_FollowsWhatTheRuleIsOn(array $conditions, string $expected): void
    {
        $db = new \Db();
        $db->row = ['discount' => '62.5'];

        self::assertSame(62.5, (new PriceRuleRepository($db))->highestDiscount($conditions, 1, 15.0, 0.0, 0.0));
        self::assertStringContainsString($expected, $db->queries[0]);
    }

    public function testHighestDiscount_AttributeCondition_PicksTheCombinationsHoldingIt(): void
    {
        $db = new \Db();
        $db->row = ['discount' => '10'];

        (new PriceRuleRepository($db))->highestDiscount([[self::ATTRIBUTE]], 1, null, 5.0, 0.0);

        self::assertStringContainsString('y.`id_product_attribute` = pas.`id_product_attribute` AND y.`id_attribute` = 7', $db->queries[0]);
    }

    public function testHighestDiscount_NothingPriced_IsNull(): void
    {
        $db = new \Db();
        $db->row = ['discount' => null];

        self::assertNull((new PriceRuleRepository($db))->highestDiscount([], 1, null, 5.0, 0.0));
    }

    public function testHighestDiscount_PriceRaised_IsZero(): void
    {
        $db = new \Db();
        $db->row = ['discount' => '-40'];

        self::assertSame(0.0, (new PriceRuleRepository($db))->highestDiscount([], 1, 90.0, 0.0, 0.0));
    }
}
