<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CatalogStructure;

use Mintfull\MintyMcpServer\CatalogStructure\FeatureRepository;
use Mintfull\MintyMcpServer\Support\CoreFeatures;
use PHPUnit\Framework\TestCase;

/**
 * Positions of the feature values: stored from PrestaShop 9, their rank in the id order before
 * (the stub FeatureValue has no position property, as on PrestaShop 8).
 */
final class FeatureRepositoryValuesTest extends TestCase
{
    private \Db $db;

    protected function setUp(): void
    {
        $this->db = new \Db();
        $this->db->rows = [
            ['id_feature_value' => 40, 'value' => 'Coton', 'custom' => 0, 'position' => 0, 'products_count' => 3],
            ['id_feature_value' => 42, 'value' => 'Lin', 'custom' => 0, 'position' => 0, 'products_count' => 1],
        ];
        self::setPositionsSupport(null);
    }

    protected function tearDown(): void
    {
        self::setPositionsSupport(null);
    }

    public function testValues_NoPositionInTheCore_RanksThemInTheIdOrder(): void
    {
        $values = (new FeatureRepository($this->db))->values(6, 1, 1, false, 2, 0);

        self::assertFalse(CoreFeatures::featureValuePositions());
        self::assertSame([1, 2], array_column($values, 'position'));
        self::assertStringContainsString('0 AS `position`', $this->db->queries[0]);
        self::assertStringNotContainsString('fv.`position`', $this->db->queries[0]);
        self::assertStringContainsString('ORDER BY fv.`custom` ASC, fv.`id_feature_value` ASC LIMIT 0, 2', $this->db->queries[0]);
    }

    public function testValues_NoPositionInTheCore_RanksFollowOnFromTheOffset(): void
    {
        $values = (new FeatureRepository($this->db))->values(6, 1, 1, false, 2, 10);

        self::assertSame([11, 12], array_column($values, 'position'));
    }

    public function testValues_PositionInTheCore_UsesTheStoredOneFromOne(): void
    {
        self::setPositionsSupport(true);
        $this->db->rows[0]['position'] = 4;
        $this->db->rows[1]['position'] = 7;

        $values = (new FeatureRepository($this->db))->values(6, 1, 1, false, 2, 10);

        self::assertSame([5, 8], array_column($values, 'position'));
        self::assertStringContainsString('ORDER BY fv.`custom` ASC, fv.`position` ASC, fv.`id_feature_value` ASC', $this->db->queries[0]);
    }

    /**
     * Forces the answer of CoreFeatures (null: asks the core again).
     */
    private static function setPositionsSupport(?bool $supported): void
    {
        $cache = new \ReflectionProperty(CoreFeatures::class, 'cache');
        $cache->setValue(null, null === $supported ? [] : ['featureValuePositions' => $supported]);
    }
}
