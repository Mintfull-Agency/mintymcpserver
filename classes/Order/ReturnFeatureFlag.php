<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

/**
 * State of the core "merchandise_return" feature flag (PrestaShop 9.x), which picks the page the
 * back office uses to change the status of a return.
 *
 * The core resolves it through FeatureFlagStateCheckerInterface (FeatureFlagManager, public in the
 * back-office and front containers of 9.0, 9.1 and 9.2) along the layers of its type, by default
 * "env,dotenv,db": the PS_FF_MERCHANDISE_RETURN environment variable, then the same variable in
 * .env / .env.local (loaded into $_ENV by the front controller), then the database. That service is
 * asked first; when it cannot be reached, the same layers are read by hand in the same order.
 */
final class ReturnFeatureFlag
{
    public const NAME = 'merchandise_return';
    public const VARIABLE = 'PS_FF_MERCHANDISE_RETURN';
    public const CHECKER = 'PrestaShop\PrestaShop\Core\FeatureFlag\FeatureFlagStateCheckerInterface';

    /**
     * @param ?bool $inDatabase the flag row of the feature_flag table, null when the core has no such flag (8.x)
     * @param ?bool $fromCore what the core checker answered, null when it could not be asked
     * @param string|false $process getenv() of the variable
     * @param array<string, mixed> $env $_ENV (filled by the Symfony Dotenv component from .env files)
     * @param array<string, mixed> $server $_SERVER (Dotenv fills it too; some servers pass variables only there)
     *
     * @return ?bool null when the core has no such flag
     */
    public static function resolve(?bool $inDatabase, ?bool $fromCore, string|false $process, array $env, array $server): ?bool
    {
        if (null === $inDatabase) {
            return null;
        }
        if (null !== $fromCore) {
            return $fromCore;
        }
        // EnvLayer: set in the process environment, even empty.
        if (false !== $process) {
            return self::toBool($process);
        }
        // DotEnvLayer, then the variables a server gives only in $_SERVER.
        foreach ([$env, $server] as $variables) {
            if (isset($variables[self::VARIABLE]) && is_scalar($variables[self::VARIABLE])) {
                return self::toBool((string) $variables[self::VARIABLE]);
            }
        }

        return $inDatabase;
    }

    /**
     * Asks the core checker of a service container.
     *
     * @return ?bool null when the container has no checker
     *
     * @throws \Throwable when the core checker fails (unknown flag, database error)
     */
    public static function fromContainer(?object $container): ?bool
    {
        if (null === $container || !method_exists($container, 'has') || !method_exists($container, 'get') || !$container->has(self::CHECKER)) {
            return null;
        }
        $checker = $container->get(self::CHECKER);
        if (!is_object($checker) || !method_exists($checker, 'isEnabled')) {
            return null;
        }

        return (bool) $checker->isEnabled(self::NAME);
    }

    private static function toBool(string $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
