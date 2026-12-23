<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration;

/**
 * The Symfony cache is cleared through another lock on each major version of the core.
 */
final class CacheClearTest extends IntegrationTestCase
{
    public function testCacheClear_ThisPrestaShop_ClearsTheSymfonyCacheAndTheShopStillAnswers(): void
    {
        $result = self::tool('cache_clear', ['dry_run' => false] + (self::countRows('ps_shop') > 1 ? ['all_shops' => true] : []));

        self::assertContains('symfony', $result['caches'], (string) $result['through']);
        // Every core has a lock but PrestaShop 1.7: the fallback without it must not hide a lock that is no longer taken.
        $version = (string) self::tool('shop_get_context', [])['shop']['prestashop_version'];
        self::assertStringContainsString(version_compare($version, '8.0.0', '>=') ? 'under the core lock' : 'without a lock', (string) $result['through']);
        // The next request rebuilds the containers.
        self::assertNotSame([], self::toolNames());
    }
}
