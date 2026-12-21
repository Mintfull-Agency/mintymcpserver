<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModuleSettingsTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $backup = [];

    protected function setUp(): void
    {
        $this->backup = \Configuration::$values;
    }

    protected function tearDown(): void
    {
        \Configuration::$values = $this->backup;
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function loginPageProvider(): iterable
    {
        yield 'existing installation, no value' => [null, true];
        yield 'new installation, closed' => ['0', false];
        yield 'always open' => ['always', true];
        yield 'opened for a while' => [(string) (time() + 900), true];
        yield 'opening expired' => [(string) (time() - 1), false];
    }

    #[DataProvider('loginPageProvider')]
    public function testLoginPage_StoredValue_TellsWhetherThePageAnswers(mixed $stored, bool $open): void
    {
        if (null === $stored) {
            unset(\Configuration::$values[ModuleSettings::KEY_OAUTH_LOGIN_PAGE]);
        } else {
            \Configuration::$values[ModuleSettings::KEY_OAUTH_LOGIN_PAGE] = $stored;
        }

        self::assertSame($open, (new ModuleSettings())->loginPage(1)->isOpen(time()));
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function emailCodeProvider(): iterable
    {
        yield 'no value: on by default' => [null, true];
        yield 'switched on' => ['1', true];
        yield 'switched off' => ['0', false];
    }

    #[DataProvider('emailCodeProvider')]
    public function testOauthRequiresEmailCode_StoredValue_DefaultsToOn(mixed $stored, bool $required): void
    {
        if (null === $stored) {
            unset(\Configuration::$values[ModuleSettings::KEY_OAUTH_EMAIL_CODE]);
        } else {
            \Configuration::$values[ModuleSettings::KEY_OAUTH_EMAIL_CODE] = $stored;
        }

        self::assertSame($required, (new ModuleSettings())->oauthRequiresEmailCode(1));
    }

    /**
     * @return iterable<string, array{string|null, mixed, string, bool}>
     */
    public static function namedHostsProvider(): iterable
    {
        yield 'no other application' => [null, false, '', false];
        yield 'only other applications' => ['app.example.com', false, 'app.example.com', false];
        yield 'chatgpt.com typed by hand' => ['app.example.com,chatgpt.com', false, 'app.example.com', true];
        yield 'claude.ai typed by hand' => ['claude.ai,app.example.com', false, 'app.example.com', false];
        yield 'box already ticked' => ['chatgpt.com', '1', '', true];
    }

    #[DataProvider('namedHostsProvider')]
    public function testMoveNamedApplicationsOutOfExtraHosts_StoredHosts_KeepsChatGptAllowed(?string $stored, mixed $chatGpt, string $expectedHosts, bool $expectedChatGpt): void
    {
        unset(\Configuration::$values[ModuleSettings::KEY_OAUTH_EXTRA_HOSTS], \Configuration::$values[ModuleSettings::KEY_OAUTH_ALLOW_CHATGPT]);
        if (null !== $stored) {
            \Configuration::$values[ModuleSettings::KEY_OAUTH_EXTRA_HOSTS] = $stored;
        }
        if (false !== $chatGpt) {
            \Configuration::$values[ModuleSettings::KEY_OAUTH_ALLOW_CHATGPT] = $chatGpt;
        }
        $settings = new ModuleSettings();

        $settings->moveNamedApplicationsOutOfExtraHosts();

        self::assertSame($expectedHosts, implode(',', $settings->oauthExtraRedirectHosts()));
        self::assertSame($expectedChatGpt, $settings->oauthAllowsChatGpt());
        // Idempotent: a second run finds nothing to move.
        self::assertSame([], $settings->moveNamedApplicationsOutOfExtraHosts());
    }

    /**
     * @return iterable<string, array{mixed, int, int}>
     */
    public static function priceLimitsProvider(): iterable
    {
        yield 'no value (shop upgraded from an older version): defaults' => [null, 50, 50];
        yield 'switched off' => ['0', 0, 0];
        yield 'set' => ['30', 30, 30];
        yield 'beyond the bounds' => ['5000', 100, 1000];
        yield 'negative' => ['-5', 0, 0];
        yield 'not a number: default' => ['abc', 50, 50];
    }

    #[DataProvider('priceLimitsProvider')]
    public function testPriceLimits_StoredValue_IsReadWithAFallback(mixed $stored, int $discount, int $priceChange): void
    {
        unset(\Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT], \Configuration::$values[ModuleSettings::KEY_MAX_PRICE_CHANGE_PERCENT]);
        if (null !== $stored) {
            \Configuration::$values[ModuleSettings::KEY_MAX_DISCOUNT_PERCENT] = $stored;
            \Configuration::$values[ModuleSettings::KEY_MAX_PRICE_CHANGE_PERCENT] = $stored;
        }
        $settings = new ModuleSettings();

        self::assertSame($discount, $settings->maxDiscountPercent(1));
        self::assertSame($priceChange, $settings->maxPriceChangePercent(1));
    }

    /**
     * @return iterable<string, array{mixed, int, int|null}>
     */
    public static function percentLimitInputProvider(): iterable
    {
        yield 'empty: refused, not 0' => ['', 100, null];
        yield 'spaces only' => ['  ', 100, null];
        yield 'missing' => [null, 100, null];
        yield 'zero: no limit' => ['0', 100, 0];
        yield 'whole number' => ['30', 100, 30];
        yield 'spaces around' => [' 30 ', 100, 30];
        yield 'at the bound' => ['100', 100, 100];
        yield 'above the bound' => ['101', 100, null];
        yield 'decimal' => ['12.5', 100, null];
        yield 'negative' => ['-5', 100, null];
        yield 'text' => ['abc', 1000, null];
        yield 'price change bound' => ['1000', 1000, 1000];
        yield 'empty daily cap of the e-mails to customers: refused, not 0' => ['', ModuleSettings::MESSAGES_DAILY_CAP_BOUND, null];
        yield 'daily cap at its bound' => ['500', ModuleSettings::MESSAGES_DAILY_CAP_BOUND, 500];
        yield 'daily cap above its bound' => ['501', ModuleSettings::MESSAGES_DAILY_CAP_BOUND, null];
        yield 'empty delay per customer: refused, not 0' => ['', ModuleSettings::MESSAGES_COOLDOWN_DAYS_BOUND, null];
        yield 'delay per customer above its bound' => ['366', ModuleSettings::MESSAGES_COOLDOWN_DAYS_BOUND, null];
    }

    #[DataProvider('percentLimitInputProvider')]
    public function testParsePercentLimit_FormValue_IsAWholeNumberWithinTheBoundOrNull(mixed $raw, int $bound, ?int $expected): void
    {
        self::assertSame($expected, ModuleSettings::parsePercentLimit($raw, $bound));
    }
}
