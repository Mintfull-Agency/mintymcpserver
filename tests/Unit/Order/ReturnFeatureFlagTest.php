<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\ReturnFeatureFlag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReturnFeatureFlagTest extends TestCase
{
    /**
     * @param array<string, mixed> $env
     * @param array<string, mixed> $server
     */
    #[DataProvider('layers')]
    public function testResolve_FollowsTheLayersOfTheCore(?bool $inDatabase, ?bool $fromCore, string|false $process, array $env, array $server, ?bool $expected): void
    {
        self::assertSame($expected, ReturnFeatureFlag::resolve($inDatabase, $fromCore, $process, $env, $server));
    }

    /**
     * @return array<string, array{?bool, ?bool, string|false, array<string, mixed>, array<string, mixed>, ?bool}>
     */
    public static function layers(): array
    {
        $on = [ReturnFeatureFlag::VARIABLE => 'true'];
        $off = [ReturnFeatureFlag::VARIABLE => '0'];

        return [
            'no flag in the core (8.x), whatever the environment' => [null, true, '1', $on, $on, null],
            'the core checker wins' => [true, false, '1', $on, $on, false],
            'fallback: process environment first' => [true, null, '0', $on, $on, false],
            'fallback: an empty variable is set, as for the core' => [true, null, '', [], [], false],
            'fallback: .env / .env.local ($_ENV) before the database' => [true, null, false, $off, $on, false],
            'fallback: $_SERVER before the database' => [false, null, false, [], $on, true],
            'fallback: the database last' => [true, null, false, [], [], true],
        ];
    }

    public function testFromContainer_WithTheCoreChecker_AsksItForTheFlag(): void
    {
        $checker = new class () {
            /** @var list<string> */
            public array $asked = [];

            public function isEnabled(string $name): bool
            {
                $this->asked[] = $name;

                return true;
            }
        };

        self::assertTrue(ReturnFeatureFlag::fromContainer(self::container([ReturnFeatureFlag::CHECKER => $checker])));
        self::assertSame(['merchandise_return'], $checker->asked);
    }

    public function testFromContainer_WithoutContainerOrChecker_IsUnknown(): void
    {
        self::assertNull(ReturnFeatureFlag::fromContainer(null));
        self::assertNull(ReturnFeatureFlag::fromContainer(self::container([])));
    }

    /**
     * @param array<string, object> $services
     */
    private static function container(array $services): object
    {
        return new class ($services) {
            /** @param array<string, object> $services */
            public function __construct(private readonly array $services)
            {
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }

            public function get(string $id): object
            {
                return $this->services[$id];
            }
        };
    }
}
