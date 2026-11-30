<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\OAuth;

use Mintfull\MintyMcpServer\OAuth\OAuthMetadata;
use Mintfull\MintyMcpServer\OAuth\OAuthUrls;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use PHPUnit\Framework\TestCase;

final class OAuthMetadataTest extends TestCase
{
    protected function tearDown(): void
    {
        RightCatalog::useShared(null);
    }

    public function testScopesSupported_ListsBuiltInAndModuleRights(): void
    {
        $catalog = new RightCatalog();
        $catalog->register(new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the reports'), 'mymodule');
        RightCatalog::useShared($catalog);
        $urls = new OAuthUrls('https://shop.fr/', true);

        $expected = array_merge(Capability::toValues(Capability::cases()), ['mymodule.reports.read']);

        self::assertSame($expected, OAuthMetadata::protectedResource($urls, 'Shop')['scopes_supported']);
        self::assertSame($expected, OAuthMetadata::authorizationServer($urls)['scopes_supported']);
    }
}
