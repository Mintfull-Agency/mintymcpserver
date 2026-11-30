<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\OAuth\LoginPageState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LoginPageStateTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /**
     * @return iterable<string, array{mixed, bool, bool}>
     */
    public static function storedProvider(): iterable
    {
        yield 'no value (installed before the setting)' => [false, true, true];
        yield 'null' => [null, true, true];
        yield 'always' => ['always', true, true];
        yield 'closed' => ['0', false, false];
        yield 'empty' => ['', false, false];
        yield 'garbage' => ['open', false, false];
        yield 'open until later' => [(string) (self::NOW + 60), false, true];
        yield 'open until earlier' => [(string) (self::NOW - 1), false, false];
    }

    #[DataProvider('storedProvider')]
    public function testFromStored_AnyValue_GivesTheRightState(mixed $stored, bool $always, bool $open): void
    {
        $state = LoginPageState::fromStored($stored);

        self::assertSame($always, $state->alwaysOpen);
        self::assertSame($open, $state->isOpen(self::NOW));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function durationProvider(): iterable
    {
        foreach (LoginPageState::DURATIONS as $minutes) {
            yield $minutes . ' minutes' => [$minutes];
        }
    }

    #[DataProvider('durationProvider')]
    public function testOpenFor_OfferedDuration_ClosesByItselfAtTheEnd(int $minutes): void
    {
        $state = LoginPageState::openFor($minutes, self::NOW);

        self::assertTrue($state->isOpen(self::NOW + $minutes * 60 - 1));
        self::assertFalse($state->isOpen(self::NOW + $minutes * 60));
        self::assertSame($minutes * 60, $state->remainingSeconds(self::NOW));
        self::assertSame(0, $state->remainingSeconds(self::NOW + $minutes * 60 + 10));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function invalidDurationProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-15];
        yield 'not offered' => [30];
        yield 'a year' => [525600];
    }

    #[DataProvider('invalidDurationProvider')]
    public function testOpenFor_DurationNotOffered_Throws(int $minutes): void
    {
        $this->expectException(\InvalidArgumentException::class);

        LoginPageState::openFor($minutes, self::NOW);
    }

    public function testToStored_RoundTrip_KeepsTheState(): void
    {
        $open = LoginPageState::openFor(60, self::NOW);

        self::assertSame('always', LoginPageState::alwaysOpen()->toStored());
        self::assertSame('0', LoginPageState::closed()->toStored());
        self::assertSame($open->openUntil, LoginPageState::fromStored($open->toStored())->openUntil);
        self::assertNull(LoginPageState::alwaysOpen()->remainingSeconds(self::NOW));
        self::assertFalse(LoginPageState::closed()->isOpen(self::NOW));
    }
}
