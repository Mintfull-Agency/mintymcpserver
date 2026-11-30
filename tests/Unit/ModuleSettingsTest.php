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
}
