<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Seo\Fetch;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Seo\Fetch\FetchResult;
use Mintfull\MintyMcpServer\Seo\Fetch\PageClient;
use Mintfull\MintyMcpServer\Seo\Fetch\PageResponse;
use Mintfull\MintyMcpServer\Seo\Fetch\ShopFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ShopFetcherTest extends TestCase
{
    private PageClient&MockObject $client;

    protected function setUp(): void
    {
        $this->client = $this->createMock(PageClient::class);
    }

    public function testAbsolute_Path_IsTakenFromTheMainDomain(): void
    {
        self::assertSame('https://shop.example/fr/3-v%C3%AAtements%20femme', $this->fetcher()->absolute('/fr/3-vêtements femme#top'));
    }

    #[DataProvider('refusedAddresses')]
    public function testAbsolute_AddressOutsideTheRules_IsRefused(string $url, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        $this->fetcher()->absolute($url);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedAddresses(): array
    {
        return [
            'plain http' => ['http://shop.example/', 'Only https'],
            'other site' => ['https://evil.example/', 'not an address of this shop'],
            'look-alike host' => ['https://shop.example.evil.example/', 'not an address of this shop'],
            'internal service' => ['https://169.254.169.254/latest/meta-data/', 'not an address of this shop'],
            'credentials' => ['https://user:pass@shop.example/', 'credentials'],
            'backslash' => ['https://shop.example\\@evil.example/', 'Give an address'],
            'file scheme' => ['file:///etc/passwd', 'Give an address'],
            'protocol-relative' => ['//evil.example/x', 'Give an address'],
            'empty' => ['  ', 'Give an address'],
        ];
    }

    public function testIsShopUrl_SecondaryDomainWithPort_IsAccepted(): void
    {
        $fetcher = $this->fetcher();

        self::assertTrue($fetcher->isShopUrl('https://www.shop.example:8443/fr/'));
        self::assertFalse($fetcher->isShopUrl('https://www.shop.example/fr/'));
    }

    public function testFetch_RedirectInsideTheShop_IsFollowedOnThePinnedAddress(): void
    {
        $this->client->expects(self::exactly(2))->method('get')
            ->with(self::anything(), '51.38.1.1', self::anything(), self::anything(), ShopFetcher::USER_AGENT)
            ->willReturnOnConsecutiveCalls(
                new PageResponse(301, ['location' => '/fr/accueil'], '', 5),
                new PageResponse(200, ['content-type' => 'text/html'], '<html></html>', 7)
            );

        $result = $this->fetcher()->fetch('https://shop.example/');

        self::assertTrue($result->isOk());
        self::assertSame('https://shop.example/fr/accueil', $result->finalUrl);
        self::assertSame([['url' => 'https://shop.example/', 'status' => 301, 'location' => 'https://shop.example/fr/accueil']], $result->redirects);
    }

    public function testFetch_RedirectToAnotherHost_IsNotFollowed(): void
    {
        $this->client->expects(self::once())->method('get')->willReturn(new PageResponse(302, ['location' => 'https://evil.example/steal'], '', 5));

        $result = $this->fetcher()->fetch('https://shop.example/');

        self::assertSame(FetchResult::OUTSIDE_SHOP, $result->stopped);
        self::assertSame('https://evil.example/steal', $result->finalUrl);
        self::assertSame(0, $result->status());
    }

    public function testFetch_RedirectToPlainHttp_IsNotFollowed(): void
    {
        $this->client->expects(self::once())->method('get')->willReturn(new PageResponse(301, ['location' => 'http://shop.example/'], '', 5));

        self::assertSame(FetchResult::OUTSIDE_SHOP, $this->fetcher()->fetch('https://shop.example/')->stopped);
    }

    public function testFetch_EndlessRedirects_StopAfterTheLimit(): void
    {
        $this->client->expects(self::exactly(ShopFetcher::MAX_REDIRECTS + 1))->method('get')->willReturn(new PageResponse(302, ['location' => '/loop'], '', 1));

        self::assertSame(FetchResult::TOO_MANY_REDIRECTS, $this->fetcher()->fetch('https://shop.example/loop')->stopped);
    }

    public function testFetch_DomainResolvingToAPrivateAddress_IsRefusedBeforeAnyRequest(): void
    {
        $this->client->expects(self::never())->method('get');
        $fetcher = new ShopFetcher($this->client, static fn (string $host): array => ['10.0.0.12'], ['shop.example'], 'https://shop.example');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('not a public address');

        $fetcher->fetch('https://shop.example/');
    }

    public function testFetch_RequestBudgetSpent_StopsWithoutRequest(): void
    {
        $this->client->expects(self::exactly(2))->method('get')->willReturn(new PageResponse(200, [], '', 1));
        $fetcher = new ShopFetcher($this->client, static fn (string $host): array => ['51.38.1.1'], ['shop.example'], 'https://shop.example', 60, 2);

        $fetcher->fetch('https://shop.example/a');
        $fetcher->fetch('https://shop.example/b');

        self::assertSame(FetchResult::REQUEST_LIMIT, $fetcher->fetch('https://shop.example/c')->stopped);
        self::assertFalse($fetcher->timeLeft());
    }

    public function testAssertNotBehindAuth_401_ThrowsAClearError(): void
    {
        $this->client->method('get')->willReturn(new PageResponse(401, ['www-authenticate' => 'Basic realm="preprod"'], '', 3));

        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('behind an HTTP password');

        ShopFetcher::assertNotBehindAuth($this->fetcher()->fetch('https://shop.example/'));
    }

    #[DataProvider('relativeLinks')]
    public function testResolveRelative_Link_GivesTheAbsoluteAddress(string $link, string $expected): void
    {
        self::assertSame($expected, ShopFetcher::resolveRelative('https://shop.example/fr/cat/page.html?x=1', $link));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function relativeLinks(): array
    {
        return [
            'absolute' => ['https://other.example/a#b', 'https://other.example/a'],
            'root' => ['/en/', 'https://shop.example/en/'],
            'protocol-relative' => ['//cdn.example/x.js', 'https://cdn.example/x.js'],
            'sibling' => ['other.html', 'https://shop.example/fr/cat/other.html'],
            'parent' => ['../up', 'https://shop.example/fr/up'],
            'query only' => ['?page=2', 'https://shop.example/fr/cat/page.html?page=2'],
        ];
    }

    private function fetcher(): ShopFetcher
    {
        return new ShopFetcher(
            $this->client,
            static fn (string $host): array => ['51.38.1.1'],
            ['shop.example', 'www.shop.example:8443'],
            'https://shop.example'
        );
    }
}
