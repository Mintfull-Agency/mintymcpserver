<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ConfigurationWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigurationWriterTest extends TestCase
{
    private const MODULES = '/var/www/html/modules/';
    private const CLASSES = '/var/www/html/classes/';

    /**
     * The frames above Configuration::updateValue(): the history hook of this module, run by Hook::exec().
     *
     * @return list<array{file?: string, class?: string, function?: string}>
     */
    private static function hookFrames(): array
    {
        return [
            ['file' => '/var/www/html/modules/mintymcpserver/mintymcpserver.php', 'class' => 'MintyMcpServer', 'function' => '{closure}'],
            ['file' => '/var/www/html/modules/mintymcpserver/mintymcpserver.php', 'class' => 'MintyMcpServer', 'function' => 'reportWrite'],
            ['file' => '/var/www/html/classes/Hook.php', 'class' => 'MintyMcpServer', 'function' => 'hookActionConfigurationUpdateValueBefore'],
            ['file' => '/var/www/html/classes/Configuration.php', 'class' => 'HookCore', 'function' => 'exec'],
        ];
    }

    /**
     * @return iterable<string, array{list<array{file?: string, class?: string, function?: string}>, string|null}>
     */
    public static function provideStacks(): iterable
    {
        yield 'token refreshed by another module from a hook of the tool' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/modules/ps_accounts/src/Adapter/Configuration.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/ps_accounts/src/Repository/ConfigurationRepository.php', 'class' => 'PrestaShop\Module\PsAccounts\Adapter\Configuration', 'function' => 'set'],
            ['file' => '/var/www/html/classes/Hook.php', 'class' => 'Ps_accounts', 'function' => 'hookActionObjectStockAvailableUpdateAfter'],
            ['file' => '/var/www/html/modules/mintymcpserver/classes/Stock/StockGateway.php', 'class' => 'StockAvailableCore', 'function' => 'update'],
        ], 'ps_accounts'];
        yield 'token refreshed through Hook::exec() and coreCallHook()' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/modules/othermodule/src/TokenStore.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/othermodule/othermodule.php', 'class' => 'Othermodule\TokenStore', 'function' => 'refresh'],
            ['file' => '/var/www/html/src/Adapter/Hook/HookDispatcher.php', 'class' => 'HookCore', 'function' => 'coreCallHook'],
            ['file' => '/var/www/html/modules/mintymcpserver/classes/Catalog/Writer.php', 'class' => 'HookCore', 'function' => 'exec'],
        ], 'othermodule'];
        yield 'key written by a tool of this module' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/modules/mintymcpserver/classes/ShopAdmin/MenuWriter.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/mintymcpserver/classes/Mcp/ToolRegistry.php', 'class' => 'MenuWriter', 'function' => 'save'],
            ['file' => '/var/www/html/modules/mintymcpserver/controllers/front/mcp.php', 'class' => 'ToolRegistry', 'function' => 'call'],
        ], null];
        yield 'key written on purpose by the tool of an extension module' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/modules/mymod/src/Mcp/ApiKeyTool.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/mintymcpserver/classes/Mcp/ToolRegistry.php', 'class' => 'Mymod\Mcp\ApiKeyTool', 'function' => '{closure}'],
            ['file' => '/var/www/html/modules/mintymcpserver/controllers/front/mcp.php', 'class' => 'ToolRegistry', 'function' => 'call'],
            ['file' => '/var/www/html/classes/controller/Controller.php', 'class' => 'MintymcpserverMcpModuleFrontController', 'function' => 'postProcess'],
            ['file' => '/var/www/html/classes/Dispatcher.php', 'class' => 'ControllerCore', 'function' => 'run'],
        ], null];
        yield 'global value written by another module from a hook' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/classes/Configuration.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/othermodule/othermodule.php', 'class' => 'Configuration', 'function' => 'updateGlobalValue'],
            ['file' => '/var/www/html/classes/Hook.php', 'class' => 'Othermodule', 'function' => 'hookActionProductUpdate'],
        ], 'othermodule'];
        yield 'global value written by another module outside any hook' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/classes/Configuration.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/othermodule/othermodule.php', 'class' => 'Configuration', 'function' => 'updateGlobalValue'],
        ], null];
        yield 'core service, through the Symfony adapter, called by the tool' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/src/Adapter/Configuration.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/src/Core/Domain/Something.php', 'class' => 'PrestaShop\PrestaShop\Adapter\Configuration', 'function' => 'set'],
            ['file' => '/var/www/html/modules/mintymcpserver/classes/Catalog/Writer.php', 'class' => 'Some\Handler', 'function' => 'handle'],
        ], null];
        yield 'core alone' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/classes/SpecificPrice.php', 'class' => 'ConfigurationCore', 'function' => 'updateGlobalValue'],
            ['file' => '/var/www/html/index.php', 'function' => 'dispatch'],
        ], null];
        yield 'no configuration write in the stack' => [self::hookFrames(), null];
        yield 'frame without a file' => [[
            ...self::hookFrames(),
            ['class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/othermodule/othermodule.php', 'class' => 'Othermodule\Repo', 'function' => 'save'],
            ['file' => '/var/www/html/classes/Hook.php', 'class' => 'Othermodule', 'function' => 'hookActionProductUpdate'],
        ], 'othermodule'];
        yield 'a module file named Hook.php is not the core dispatcher' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/modules/othermodule/src/Repo.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/othermodule/classes/Hook.php', 'class' => 'Othermodule\Repo', 'function' => 'save'],
            ['file' => '/var/www/html/modules/othermodule/othermodule.php', 'class' => 'Othermodule\Hook', 'function' => 'run'],
        ], null];
    }

    /**
     * @param list<array{file?: string, class?: string, function?: string}> $frames
     */
    #[DataProvider('provideStacks')]
    public function testHookedModuleOf_Stack_IsTheInnermostModuleCalledByAHook(array $frames, ?string $expected): void
    {
        self::assertSame($expected, ConfigurationWriter::hookedModuleOf($frames, self::MODULES, self::CLASSES));
    }

    public function testHookedModuleOf_WindowsPaths_AreNormalised(): void
    {
        $frames = [
            ['file' => 'C:\www\modules\othermodule\src\Repo.php', 'class' => 'Configuration', 'function' => 'updateValue'],
            ['file' => 'C:\www\classes\Hook.php', 'class' => 'Othermodule', 'function' => 'hookActionProductUpdate'],
        ];

        self::assertSame('othermodule', ConfigurationWriter::hookedModuleOf($frames, 'C:\www\modules\\', 'C:\www\classes'));
    }
}
