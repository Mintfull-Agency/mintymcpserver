<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\ChangeJournal;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\McpServer;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RateLimiter;
use PHPUnit\Framework\TestCase;

final class McpServerHistoryTest extends TestCase
{
    /** @var list<array{tool: string, succeeded: bool}> */
    private array $finished = [];

    /** @var list<array{0: int|null, 1: int|null}> */
    private array $links = [];

    private ?ChangeRecording $seenDuringTheCall = null;

    public function testToolsCall_WriteTool_AnnouncesTheChangeAndLinksTheAuditRow(): void
    {
        $response = $this->call('product_update');

        $texts = array_column($response['result']['content'], 'text');
        self::assertStringContainsString('change_revert with change_id 42', (string) end($texts));
        self::assertSame([['tool' => 'product_update', 'succeeded' => true]], $this->finished);
        self::assertSame([[42, 7]], $this->links);
        self::assertNotNull($this->seenDuringTheCall, 'The recording runs while the handler writes.');
        self::assertNull(ChangeCapture::active(), 'And stops with the call.');
    }

    public function testToolsCall_WriteToolFailsHalfWay_TellsHowToUndoWhatWasSaved(): void
    {
        $response = $this->call('product_fail');

        self::assertTrue($response['result']['isError']);
        self::assertStringContainsString('change_revert with change_id 42', $response['result']['structuredContent']['error']['how_to_fix']);
        self::assertSame([['tool' => 'product_fail', 'succeeded' => false]], $this->finished);
        self::assertNull(ChangeCapture::active());
    }

    public function testToolsCall_ReadTool_IsNotRecorded(): void
    {
        $response = $this->call('product_read');

        self::assertCount(1, $response['result']['content']);
        self::assertSame([], $this->finished);
    }

    /**
     * @return array<string, mixed>
     */
    private function call(string $tool): array
    {
        $registry = new ToolRegistry();
        $registry->add(new ToolDefinition('product_update', 'T', 'D', [], [], Capability::PRODUCTS_UPDATE, function (): array {
            $this->seenDuringTheCall = ChangeCapture::active();

            return ['updated' => true];
        }, readOnly: false));
        $registry->add(new ToolDefinition('product_fail', 'T', 'D', [], [], Capability::PRODUCTS_UPDATE, static function (): array {
            throw new ToolException('The second product could not be saved.', 'Check the product.');
        }, readOnly: false));
        $registry->add(new ToolDefinition('product_read', 'T', 'D', [], [], Capability::PRODUCTS_READ, static fn (): array => ['name' => 'Pull']));

        $auditLog = $this->createStub(AuditLogRepository::class);
        $auditLog->method('add')->willReturn(7);
        $logger = $this->createStub(ModuleLogger::class);
        $journal = new class (new ChangeStore(new \Db()), new FakeShopObjects(), $logger, $this) extends ChangeJournal {
            public function __construct(ChangeStore $store, FakeShopObjects $shop, ModuleLogger $logger, private readonly McpServerHistoryTest $test)
            {
                parent::__construct($store, $shop, $logger);
            }

            public function finish(?ChangeRecording $recording, AuthContext $context, bool $succeeded): ?int
            {
                if (null === $recording) {
                    return null;
                }
                ChangeCapture::end($recording);
                $this->test->finished($recording->tool, $succeeded);

                return 42;
            }

            public function linkLog(?int $idSet, ?int $idLog): void
            {
                $this->test->linked($idSet, $idLog);
            }
        };

        $server = new McpServer($registry, $auditLog, $this->createStub(RateLimiter::class), '1.0.0', 'Test shop', $logger, false, $journal);
        $effective = [Capability::PRODUCTS_READ, Capability::PRODUCTS_UPDATE];

        return (array) $server->handleMessage(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => []]],
            new AuthContext(
                new Token(1, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
                new \Employee(),
                1,
                1,
                new AccessReport($effective, []),
                '127.0.0.1'
            )
        );
    }

    public function finished(string $tool, bool $succeeded): void
    {
        $this->finished[] = ['tool' => $tool, 'succeeded' => $succeeded];
    }

    public function linked(?int $idSet, ?int $idLog): void
    {
        $this->links[] = [$idSet, $idLog];
    }
}
