<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo\Fetch;

use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Seo\SeoRepository;
use Mintfull\MintyMcpServer\Support\PublicAddressGuard;

/**
 * Builds the fetcher of one tool call, bound to the domains of the shop of the token.
 */
class ShopFetcherFactory
{
    public function __construct(
        private readonly SeoRepository $repository,
        private readonly PageClient $client,
    ) {
    }

    /**
     * @throws ToolException when the shop has no active domain or is not served in HTTPS
     */
    public function forShop(int $idShop, int $budgetSeconds = 60, int $maxRequests = 250): ShopFetcher
    {
        if (!\Configuration::get('PS_SSL_ENABLED', null, null, $idShop)) {
            throw new ToolException(
                'This shop is not served in HTTPS (Shop Parameters > General > Enable SSL is off): public page audits only fetch https addresses.',
                'Enable SSL on the shop first; search engines favour HTTPS shops anyway.'
            );
        }
        $hosts = [];
        $main = null;
        foreach ($this->repository->shopUrls($idShop) as $url) {
            if (!$url['active']) {
                continue;
            }
            foreach ([$url['domain_ssl'], $url['domain']] as $domain) {
                $domain = strtolower(trim($domain));
                if ('' !== $domain) {
                    $hosts[] = str_ends_with($domain, ':443') ? substr($domain, 0, -4) : $domain;
                }
            }
            $main ??= strtolower(trim($url['domain_ssl']));
        }
        if (null === $main || '' === $main) {
            throw new ToolException('This shop has no active domain (Advanced Parameters > Multistore > Shop URLs).', 'Set an active main URL for the shop first.');
        }

        return new ShopFetcher(
            $this->client,
            static fn (string $host): array => PublicAddressGuard::resolve($host),
            array_values(array_unique($hosts)),
            'https://' . (str_ends_with($main, ':443') ? substr($main, 0, -4) : $main),
            $budgetSeconds,
            $maxRequests
        );
    }
}
