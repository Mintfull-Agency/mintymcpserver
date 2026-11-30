<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\CategoryService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\CategoryTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CategoryToolsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsafeHtmlProvider(): iterable
    {
        yield 'create with srcdoc' => ['category_create', '<iframe srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"></iframe>'];
        yield 'update with encoded link' => ['category_update', '<a href="&#106;avascript:alert(1)">x</a>'];
    }

    #[DataProvider('unsafeHtmlProvider')]
    public function testCreateOrUpdate_ScriptInHtmlDescription_IsRefusedBeforeTheService(string $toolName, string $html): void
    {
        $service = $this->createMock(CategoryService::class);
        $service->expects(self::never())->method('create');
        $service->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('description');

        ($this->tool($service, $toolName)->handler)(
            new Args(['id_category' => 3, 'name' => 'Shoes', 'description' => $html]),
            $this->context()
        );
    }

    public function testUpdate_OrdinaryHtmlDescription_ReachesTheService(): void
    {
        $service = $this->createMock(CategoryService::class);
        $service->expects(self::once())->method('update')->willReturn(['id_category' => 3]);

        ($this->tool($service, 'category_update')->handler)(
            new Args(['id_category' => 3, 'description' => '<p>Our <a href="/content/1-delivery">delivery</a> terms.</p>']),
            $this->context()
        );
    }

    private function tool(CategoryService $service, string $name): ToolDefinition
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('toLangValues')->willReturnCallback(static fn (mixed $value): array => [1 => (string) $value]);

        foreach ((new CategoryTools($service, $languages))->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    private function context(): AuthContext
    {
        $effective = [Capability::PRODUCTS_READ, Capability::CATEGORIES_CREATE, Capability::CATEGORIES_UPDATE];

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
