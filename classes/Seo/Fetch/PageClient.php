<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo\Fetch;

/**
 * One HTTP GET, without following redirects, connected to an address checked beforehand.
 * Injected so that the audits are tested without any network.
 */
interface PageClient
{
    /**
     * @param string $ip the address to connect to: the host is never resolved a second time
     */
    public function get(string $url, string $ip, int $timeoutSeconds, int $maxBytes, string $userAgent): PageResponse;
}
