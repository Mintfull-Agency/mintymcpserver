<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

/**
 * Matches an IP against exact addresses or CIDR ranges (IPv4 and IPv6).
 */
final class IpMatcher
{
    /**
     * @param list<string> $rules
     */
    public static function matchesAny(string $ip, array $rules): bool
    {
        foreach ($rules as $rule) {
            if (self::matches($ip, $rule)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(string $ip, string $rule): bool
    {
        $ipBinary = self::toBinary($ip);
        if (null === $ipBinary) {
            return false;
        }

        if (!str_contains($rule, '/')) {
            return self::toBinary($rule) === $ipBinary;
        }

        [$subnet, $bits] = explode('/', $rule, 2);
        $subnetBinary = self::toBinary($subnet);
        if (null === $subnetBinary || strlen($subnetBinary) !== strlen($ipBinary) || !ctype_digit($bits)) {
            return false;
        }

        $bits = (int) $bits;
        if ($bits > strlen($ipBinary) * 8) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        if (0 !== strncmp($ipBinary, $subnetBinary, $fullBytes)) {
            return false;
        }

        $remainingBits = $bits % 8;
        if (0 === $remainingBits) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBinary[$fullBytes]) & $mask) === (ord($subnetBinary[$fullBytes]) & $mask);
    }

    private static function toBinary(string $ip): ?string
    {
        if (false === filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }

        $binary = inet_pton($ip);

        return false === $binary ? null : $binary;
    }

    public static function isValidRule(string $rule): bool
    {
        if (!str_contains($rule, '/')) {
            return false !== filter_var($rule, FILTER_VALIDATE_IP);
        }

        [$subnet, $bits] = explode('/', $rule, 2);
        if (false === filter_var($subnet, FILTER_VALIDATE_IP) || !ctype_digit($bits)) {
            return false;
        }

        $max = str_contains($subnet, ':') ? 128 : 32;

        return (int) $bits <= $max;
    }

    /**
     * Parses a comma or newline separated list.
     *
     * @return list<string>
     */
    public static function parseList(?string $raw): array
    {
        if (null === $raw || '' === trim($raw)) {
            return [];
        }

        $parts = preg_split('/[\s,;]+/', trim($raw)) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => '' !== $part));
    }
}
