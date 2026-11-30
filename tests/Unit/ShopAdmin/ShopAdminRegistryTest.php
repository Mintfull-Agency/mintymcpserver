<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ShopAdmin;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\ShopAdmin\CacheClearer;
use Mintfull\MintyMcpServer\ShopAdmin\CacheSettings;
use Mintfull\MintyMcpServer\ShopAdmin\MenuRepository;
use Mintfull\MintyMcpServer\ShopAdmin\MenuWriter;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleFiles;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleRepository;
use Mintfull\MintyMcpServer\ShopAdmin\ModuleSwitcher;
use Mintfull\MintyMcpServer\ShopAdmin\ShopDirectory;
use Mintfull\MintyMcpServer\ShopAdmin\ThemeReader;
use Mintfull\MintyMcpServer\ShopAdmin\ThemeWriter;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\CacheTools;
use Mintfull\MintyMcpServer\Tool\MenuTools;
use Mintfull\MintyMcpServer\Tool\ModuleTools;
use Mintfull\MintyMcpServer\Tool\ThemeTools;
use PHPUnit\Framework\TestCase;

final class ShopAdminRegistryTest extends TestCase
{
    public function testAddProvider_ShopAdminGroup_RegistersEveryToolAndPrompt(): void
    {
        $logger = $this->createStub(ModuleLogger::class);
        $languages = $this->createStub(LanguageResolver::class);
        $shops = $this->createStub(ShopDirectory::class);
        $registry = new ToolRegistry();

        $registry->addProvider(new ModuleTools($this->createStub(ModuleRepository::class), $this->createStub(ModuleFiles::class), $this->createStub(ModuleSwitcher::class), $shops, $logger));
        $registry->addProvider(new MenuTools($this->createStub(MenuRepository::class), $this->createStub(MenuWriter::class), $languages, $logger));
        $registry->addProvider(new ThemeTools($this->createStub(ThemeReader::class), $this->createStub(ThemeWriter::class), $languages, $logger));
        $registry->addProvider(new CacheTools($this->createStub(CacheSettings::class), $this->createStub(CacheClearer::class), $shops, $logger));

        self::assertCount(10, $registry->all());
        foreach (['shop_modules_review', 'shop_storefront_menu', 'shop_cache_maintenance'] as $prompt) {
            self::assertNotNull($registry->prompt($prompt), $prompt);
        }
    }
}
