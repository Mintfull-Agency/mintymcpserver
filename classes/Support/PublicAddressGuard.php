<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Keeps outgoing requests of the shop on public addresses: the shop must never be used
 * to reach its own network (SSRF). Shared by the media import and the public page audits.
 */
final class PublicAddressGuard
{
    /**
     * IPv4 ranges never fetched, on top of what filter_var() refuses: PHP 8.1 lets
     * shared address space (CGNAT), benchmarking and multicast through.
     */
    private const BLOCKED_IPV4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /**
     * IPv6 ranges never fetched, inside the global unicast range 2000::/3 (the only one fetched).
     * The ones that embed an IPv4 address (mapped, NAT64, 6to4) are checked through that address
     * instead, see embeddedIpv4().
     */
    private const BLOCKED_IPV6 = [
        '2001::/32', '2001:db8::/32', '3fff::/20',
    ];

    /** Global unicast IPv6: anything outside (loopback, unique local, link local, multicast...) is not public. */
    private const GLOBAL_IPV6 = '2000::/3';

    /**
     * A host name in letters, digits, hyphens and underscores only. cURL decodes a percent-encoded
     * host and converts an internationalized one, so such a host would be connected to under
     * another name than the one checked.
     */
    private const HOST_NAME = '/^(?=.{1,253}\.?$)[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?)*\.?$/i';

    /**
     * A last label that is a number (decimal, octal or hex): cURL reads such a host as an IPv4
     * address in shorthand (2130706433, 127.1, 0x7f.0.0.1, 0177.0.0.1 are all 127.0.0.1) and
     * connects to it directly, past the address pinned for the host name.
     */
    private const NUMERIC_LABEL = '/(?:^|\.)(?:0x[0-9a-f]*|[0-9]+)\.?$/i';

    /**
     * Refuses anything but a public address.
     *
     * @param list<string> $ips addresses the host resolves to
     *
     * @throws InvalidArgumentsException
     */
    public static function assertPublic(string $host, array $ips, string $hint): void
    {
        if ([] === $ips) {
            throw new InvalidArgumentsException(sprintf('"%s" cannot be resolved.', $host), $hint);
        }
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                throw new InvalidArgumentsException(sprintf('"%s" is not a public address.', $host), $hint);
            }
        }
    }

    /**
     * Whether an address is a public unicast one. Addresses that embed an IPv4 address
     * (::ffff:a.b.c.d, NAT64, 6to4) are judged on that IPv4 address.
     */
    public static function isPublicIp(string $ip): bool
    {
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if (defined('FILTER_FLAG_GLOBAL_RANGE')) {
            $flags |= (int) constant('FILTER_FLAG_GLOBAL_RANGE');
        }
        $binary = inet_pton($ip);
        if (false === $binary || false === filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        if (16 === strlen($binary)) {
            $embedded = self::embeddedIpv4($binary);
            if (null !== $embedded) {
                return self::isPublicIp($embedded);
            }
            if (!self::inRange($binary, self::GLOBAL_IPV6)) {
                return false;
            }
            foreach (self::BLOCKED_IPV6 as $range) {
                if (self::inRange($binary, $range)) {
                    return false;
                }
            }
        } else {
            foreach (self::BLOCKED_IPV4 as $range) {
                if (self::inRange($binary, $range)) {
                    return false;
                }
            }
        }

        return false !== filter_var($ip, FILTER_VALIDATE_IP, $flags);
    }

    /**
     * Addresses (A and AAAA) a host resolves to; an IP literal resolves to itself. A host that
     * cURL would read differently (percent-encoded, internationalized, a numeric IPv4 shorthand)
     * resolves to nothing, so it is refused.
     *
     * @return list<string>
     */
    public static function resolve(string $host): array
    {
        if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        if (!self::isPlainHostName($host)) {
            return [];
        }
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        $ips = [];
        foreach (is_array($records) ? $records : [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($ip)) {
                $ips[] = $ip;
            }
        }

        return $ips;
    }

    /**
     * Whether cURL connects to a host name exactly as written, so that the address pinned for it
     * is the one used: ASCII letters, digits, hyphens and underscores, not ending with a number.
     */
    public static function isPlainHostName(string $host): bool
    {
        return 1 === preg_match(self::HOST_NAME, $host) && 1 !== preg_match(self::NUMERIC_LABEL, $host);
    }

    /**
     * IPv4 address carried by an IPv4-mapped (::ffff:0:0/96), NAT64 (64:ff9b::/96) or
     * 6to4 (2002::/16) IPv6 address, null for any other address.
     */
    private static function embeddedIpv4(string $binary): ?string
    {
        $ipv4 = null;
        if (self::inRange($binary, '::ffff:0:0/96') || self::inRange($binary, '64:ff9b::/96')) {
            $ipv4 = substr($binary, 12, 4);
        } elseif (self::inRange($binary, '2002::/16')) {
            $ipv4 = substr($binary, 2, 4);
        }

        return null === $ipv4 ? null : (string) inet_ntop($ipv4);
    }

    private static function inRange(string $binary, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $networkBinary = (string) inet_pton($network);
        if (strlen($networkBinary) !== strlen($binary)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (0 !== strncmp($binary, $networkBinary, $bytes)) {
            return false;
        }
        $remainder = $bits % 8;
        if (0 === $remainder) {
            return true;
        }
        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($binary[$bytes]) & $mask) === (ord($networkBinary[$bytes]) & $mask);
    }
}
