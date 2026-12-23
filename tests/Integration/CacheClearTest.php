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
        // The next request rebuilds the containers.
        self::assertNotSame([], self::toolNames());
    }
}
