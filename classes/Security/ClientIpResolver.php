<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Security;

/**
 * Client address used for IP allow lists and audit rows.
 *
 * X-Forwarded-For is only honoured when the direct peer is a proxy the administrator declared
 * as trusted; the client is then the rightmost hop that is not itself a trusted proxy. Unlike
 * Tools::getRemoteAddr(), a private REMOTE_ADDR alone never makes the header trustworthy.
 */
final class ClientIpResolver
{
    /**
     * @param list<string> $trustedProxies IPs or CIDR ranges
     */
    public static function resolve(string $remoteAddr, ?string $forwardedFor, array $trustedProxies): string
    {
        if ([] === $trustedProxies
            || null === $forwardedFor
            || '' === trim($forwardedFor)
            || !IpMatcher::matchesAny($remoteAddr, $trustedProxies)
        ) {
            return $remoteAddr;
        }

        $hops = array_reverse(array_map('trim', explode(',', $forwardedFor)));
        foreach ($hops as $hop) {
            if (false === filter_var($hop, FILTER_VALIDATE_IP)) {
                // A malformed hop means the chain cannot be trusted past this point.
                return $remoteAddr;
            }
            if (!IpMatcher::matchesAny($hop, $trustedProxies)) {
                return $hop;
            }
        }

        return $remoteAddr;
    }
}
