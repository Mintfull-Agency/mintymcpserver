<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Upgrade;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures.php';
require_once __DIR__ . '/../History/fixtures.php';
require_once __DIR__ . '/../../../upgrade/upgrade-1.2.4.php';

final class Upgrade124Test extends TestCase
{
    /** @var array<string, mixed> */
    private array $configuration = [];

    protected function setUp(): void
    {
        $this->configuration = \Configuration::$values;
    }

    protected function tearDown(): void
    {
        \Db::$instance = null;
        \Configuration::$values = $this->configuration;
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function provideShops(): iterable
    {
        yield 'blocked: early 1.2.1 build, failed upgrade to 1.2.2' => [[], ['owner_ref', 'former_owner_ref']];
        yield 'sound 1.2.2' => [['owner_ref', 'former_owner_ref'], []];
    }

    /**
     * @param list<string> $columns
     * @param list<string> $added
     */
    #[DataProvider('provideShops')]
    public function testUpgrade_AnyShop_EndsWithBothColumnsAndTheHistoryHooks(array $columns, array $added): void
    {
        $db = new \UpgradeTestDb($columns);
        \Db::$instance = $db;
        $module = new \MintyMcpServer();

        self::assertTrue(\upgrade_module_1_2_4($module));

        $alters = $db->alters();
        self::assertCount(count($added), $alters);
        foreach ($added as $position => $column) {
            self::assertStringContainsString('ADD `' . $column . '`', $alters[$position]);
        }
        self::assertContains(\MintyMcpServer::HISTORY_HOOKS, $module->registered);
    }

    public function testUpgrade_ChatGptTypedAsAnotherApplication_TicksTheChatGptBoxToo(): void
    {
        \Db::$instance = new \UpgradeTestDb(['owner_ref', 'former_owner_ref']);
        \Configuration::$values[ModuleSettings::KEY_OAUTH_EXTRA_HOSTS] = 'app.example.com,chatgpt.com';
        unset(\Configuration::$values[ModuleSettings::KEY_OAUTH_ALLOW_CHATGPT]);
        \PrestaShopLogger::$messages = [];
        // No log folder here: ModuleLogger falls back to the PHP error log, kept quiet.
        $errorLog = (string) ini_set('error_log', '/dev/null');

        try {
            self::assertTrue(\upgrade_module_1_2_4(new \MintyMcpServer()));
        } finally {
            ini_set('error_log', $errorLog);
        }

        $settings = new ModuleSettings();
        self::assertTrue($settings->oauthAllowsChatGpt());
        self::assertSame(['app.example.com'], $settings->oauthExtraRedirectHosts());
        self::assertCount(1, \PrestaShopLogger::$messages, 'The move is reported in Advanced Parameters > Logs.');
        self::assertStringContainsString('chatgpt.com removed', \PrestaShopLogger::$messages[0]);
    }

    public function testUpgrade_SqlErrorDuringTheRepair_ThrowsAfterTheChatGptStep(): void
    {
        \Db::$instance = new \UpgradeTestDb([], true);
        \Configuration::$values[ModuleSettings::KEY_OAUTH_EXTRA_HOSTS] = 'chatgpt.com';
        unset(\Configuration::$values[ModuleSettings::KEY_OAUTH_ALLOW_CHATGPT]);
        $errorLog = (string) ini_set('error_log', '/dev/null');

        try {
            \upgrade_module_1_2_4(new \MintyMcpServer());
            self::fail('A failed repair must throw: returning false disables the module and still stores 1.2.4.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('history repair', $e->getMessage());
        } finally {
            ini_set('error_log', $errorLog);
        }

        self::assertTrue((new ModuleSettings())->oauthAllowsChatGpt(), 'The ChatGPT step runs first, whatever the repair does.');
    }
}
