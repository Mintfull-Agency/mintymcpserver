<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Sales;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Sales\AbandonedCartService;
use Mintfull\MintyMcpServer\Sales\InsightsService;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\SalesInsightTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class SalesInsightToolsTest extends TestCase
{
    private AbandonedCartService&MockObject $carts;
    private InsightsService&MockObject $insights;

    protected function setUp(): void
    {
        $this->carts = $this->createMock(AbandonedCartService::class);
        $this->insights = $this->createMock(InsightsService::class);
    }

    #[DataProvider('expectedTools')]
    public function testGetTools_EachTool_IsAReadWithItsCapability(string $name, Capability $capability): void
    {
        $tool = $this->tool($name);

        self::assertSame([$capability, true, false, true], [$tool->capability, $tool->readOnly, $tool->destructive, $tool->idempotent]);
    }

    /**
     * @return array<string, array{string, Capability}>
     */
    public static function expectedTools(): array
    {
        return [
            'carts_list_abandoned' => ['carts_list_abandoned', Capability::CARTS_READ],
            'stats_search_terms' => ['stats_search_terms', Capability::STATS_READ],
            'stats_viewed_not_sold' => ['stats_viewed_not_sold', Capability::STATS_READ],
            'stats_unsold_products' => ['stats_unsold_products', Capability::STATS_READ],
            'stats_category_kpis' => ['stats_category_kpis', Capability::STATS_READ],
        ];
    }

    public function testGetTools_Arguments_AreSnakeCase(): void
    {
        foreach ($this->tools()->getTools() as $tool) {
            foreach (array_keys($tool->properties) as $property) {
                self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $property, $tool->name);
            }
        }
    }

    #[DataProvider('personalDataRights')]
    public function testAbandonedCarts_PersonalDataRight_DecidesTheMasking(bool $canRead): void
    {
        $this->carts->expects(self::once())->method('list')
            ->with(null, null, 24, 'any', null, $canRead)
            ->willReturn(['carts' => []]);

        $result = $this->call('carts_list_abandoned', [], $canRead);

        self::assertSame('fr', $result['language']);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function personalDataRights(): array
    {
        return ['masked' => [false], 'revealed' => [true]];
    }

    public function testAbandonedCarts_UnknownCustomerType_IsRefused(): void
    {
        $this->carts->expects(self::never())->method('list');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('carts_list_abandoned', ['customer_type' => 'vip']);
    }

    public function testSearchTerms_BadDate_IsRefused(): void
    {
        $this->insights->expects(self::never())->method('searchTerms');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('stats_search_terms', ['date_from' => '20/11/2026']);
    }

    public function testUnsold_Defaults_AskForProductsWithStock(): void
    {
        $this->insights->expects(self::once())->method('unsold')
            ->with(null, null, 1, null, 1, 1, 20, 0)
            ->willReturn(['products' => []]);

        $this->call('stats_unsold_products', []);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $arguments, bool $canReadPersonalData = false): array
    {
        $result = ($this->tool($name)->handler)(new Args($arguments), $this->context($canReadPersonalData));
        self::assertIsArray($result);

        return $result;
    }

    private function tool(string $name): ToolDefinition
    {
        foreach ($this->tools()->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    private function tools(): SalesInsightTools
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);
        $languages->method('isoCode')->willReturn('fr');

        return new SalesInsightTools($this->carts, $this->insights, $languages);
    }

    private function context(bool $canReadPersonalData): AuthContext
    {
        $effective = [Capability::CARTS_READ, Capability::STATS_READ];
        if ($canReadPersonalData) {
            $effective[] = Capability::PERSONAL_DATA_READ;
        }

        return new AuthContext(
            new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
