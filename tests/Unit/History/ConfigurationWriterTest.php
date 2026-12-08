<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ConfigurationWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigurationWriterTest extends TestCase
{
    private const MODULES = '/var/www/html/modules/';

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
        yield 'key written by a tool of this module' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/modules/mintymcpserver/classes/ShopAdmin/MenuWriter.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
        ], 'mintymcpserver'];
        yield 'global value, through updateGlobalValue()' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/classes/Configuration.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/othermodule/othermodule.php', 'class' => 'Configuration', 'function' => 'updateGlobalValue'],
        ], 'othermodule'];
        yield 'core service, through the Symfony adapter, called by the tool' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/src/Adapter/Configuration.php', 'class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/src/Core/Domain/Something.php', 'class' => 'PrestaShop\PrestaShop\Adapter\Configuration', 'function' => 'set'],
            ['file' => '/var/www/html/modules/mintymcpserver/classes/Catalog/Writer.php', 'class' => 'Some\Handler', 'function' => 'handle'],
        ], 'mintymcpserver'];
        yield 'core alone' => [[
            ...self::hookFrames(),
            ['file' => '/var/www/html/classes/SpecificPrice.php', 'class' => 'ConfigurationCore', 'function' => 'updateGlobalValue'],
            ['file' => '/var/www/html/index.php', 'function' => 'dispatch'],
        ], null];
        yield 'no configuration write in the stack' => [self::hookFrames(), null];
        yield 'frame without a file' => [[
            ...self::hookFrames(),
            ['class' => 'ConfigurationCore', 'function' => 'updateValue'],
            ['file' => '/var/www/html/modules/othermodule/othermodule.php', 'class' => 'Othermodule', 'function' => 'hookActionProductUpdate'],
        ], 'othermodule'];
    }

    /**
     * @param list<array{file?: string, class?: string, function?: string}> $frames
     */
    #[DataProvider('provideStacks')]
    public function testModuleOf_Stack_IsTheInnermostModule(array $frames, ?string $expected): void
    {
        self::assertSame($expected, ConfigurationWriter::moduleOf($frames, self::MODULES));
    }

    public function testModuleOf_WindowsPaths_AreNormalised(): void
    {
        $frames = [['file' => 'C:\www\modules\othermodule\src\Repo.php', 'class' => 'Configuration', 'function' => 'updateValue']];

        self::assertSame('othermodule', ConfigurationWriter::moduleOf($frames, 'C:\www\modules\\'));
    }
}
