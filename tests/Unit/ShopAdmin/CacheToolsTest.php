<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\ShopAdmin\CacheClearer;
use Mintfull\MintyMcpServer\ShopAdmin\CacheSettings;
use Mintfull\MintyMcpServer\ShopAdmin\ShopDirectory;
use Mintfull\MintyMcpServer\Tool\CacheTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

final class CacheToolsTest extends ShopAdminTestCase
{
    private CacheSettings&MockObject $settings;
    private CacheClearer&MockObject $clearer;
    /** @var array<int, string> */
    private array $shopNames = [1 => 'Main'];

    protected function setUp(): void
    {
        $this->settings = $this->createMock(CacheSettings::class);
        $this->clearer = $this->createMock(CacheClearer::class);
    }

    protected function provider(): ToolProviderInterface
    {
        $shops = $this->createStub(ShopDirectory::class);
        $shops->method('names')->willReturn($this->shopNames);

        return new CacheTools($this->settings, $this->clearer, $shops, $this->createStub(ModuleLogger::class));
    }

    /**
     * @param array{0: Capability, 1: bool, 2: bool, 3: bool} $expected
     */
    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_HasItsCapabilityAndAnnotations(string $name, array $expected): void
    {
        $this->assertAnnotations($name, $expected);
    }

    /**
     * @return array<string, array{string, array{Capability, bool, bool, bool}}>
     */
    public static function expectedTools(): array
    {
        return [
            'cache_get_status' => ['cache_get_status', [Capability::CACHE_READ, true, false, true]],
            'cache_clear' => ['cache_clear', [Capability::CACHE_CLEAR, false, true, true]],
        ];
    }

    public function testGetStatus_ReadsTheShopOfTheToken(): void
    {
        $this->settings->expects(self::once())->method('read')->with(1)->willReturn(['warnings' => []]);

        self::assertSame(['warnings' => []], $this->call('cache_get_status'));
    }

    public function testClear_DefaultDryRun_ExplainsWithoutClearing(): void
    {
        $this->clearer->expects(self::never())->method('clearAll');

        $result = $this->call('cache_clear');

        self::assertTrue($result['dry_run']);
        self::assertStringContainsString('slower', $result['impact']);
    }

    public function testClear_Confirmed_ClearsEveryCache(): void
    {
        $this->clearer->expects(self::once())->method('clearAll')->willReturn(['steps' => CacheClearer::STEPS, 'through' => 'legacy calls']);

        $result = $this->call('cache_clear', ['dry_run' => false]);

        self::assertTrue($result['cleared']);
        self::assertSame(CacheClearer::STEPS, $result['caches']);
    }

    public function testClear_MultistoreWithoutAllShops_IsAConflict(): void
    {
        $this->shopNames = [1 => 'Main', 2 => 'Outlet'];
        $employee = new \Employee();
        $employee->superAdmin = true;
        $this->clearer->expects(self::never())->method('clearAll');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('Main, Outlet');

        $this->call('cache_clear', ['dry_run' => false], $employee);
    }

    public function testClear_ShopTheEmployeeCannotManage_IsForbiddenEvenWithAllShops(): void
    {
        \Shop::$multistore = true;
        $this->shopNames = [1 => 'Main', 2 => 'Outlet'];
        $this->clearer->expects(self::never())->method('clearAll');

        $this->expectException(ForbiddenException::class);

        $this->call('cache_clear', ['dry_run' => false, 'all_shops' => true]);
    }
}
