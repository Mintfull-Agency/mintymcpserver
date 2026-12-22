<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerMessage;

use Mintfull\MintyMcpServer\CustomerMessage\ButtonTarget;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageService;
use Mintfull\MintyMcpServer\CustomerMessage\MessageType;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\CustomerMessageTools;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class CustomerMessageToolsTest extends TestCase
{
    private CustomerMessageService&MockObject $service;

    protected function setUp(): void
    {
        $this->service = $this->createMock(CustomerMessageService::class);
    }

    public function testSend_Rights_AreClosedByDefaultAndNeedToReadCustomersAndCartRules(): void
    {
        $tool = $this->tool('customer_message_send');

        self::assertSame(Capability::CUSTOMER_MESSAGES_SEND, $tool->capability);
        self::assertSame([Capability::CUSTOMERS_READ, Capability::CART_RULES_READ], $tool->alsoRequires);
        self::assertSame([false, false, false], [$tool->readOnly, $tool->idempotent, $tool->logArguments]);
        self::assertFalse(UndoPolicy::records($tool));
        self::assertNotContains(Capability::CUSTOMER_MESSAGES_SEND, Capability::defaults());
    }

    public function testList_IsReadOnly(): void
    {
        $tool = $this->tool('customer_messages_list');

        self::assertSame([Capability::CUSTOMERS_READ, true], [$tool->capability, $tool->readOnly]);
    }

    public function testSend_DefaultsToDryRunAndTheShopButton(): void
    {
        $this->service->expects(self::once())->method('send')->with(
            MessageType::GOODWILL,
            [['id_customer' => 10, 'id_cart_rule' => 5], ['id_customer' => 11, 'id_cart_rule' => null]],
            'Merci',
            'Merci pour tout.',
            ButtonTarget::SHOP,
            null,
            false,
            true,
            1,
            self::callback(static fn (array $employee): bool => 4 === $employee['id'] && 'test.user@shop.test' === $employee['email']),
            9,
            false
        )->willReturn(['dry_run' => true]);

        $this->call([
            'type' => 'goodwill',
            'recipients' => [['id_customer' => 10, 'id_cart_rule' => 5], ['id_customer' => '11']],
            'title' => 'Merci',
            'message' => 'Merci pour tout.',
        ]);
    }

    public function testSend_RecipientWithAnEmailAddress_IsRefused(): void
    {
        $this->service->expects(self::never())->method('send');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('recipients[0] has unknown fields: email.');

        $this->call([
            'type' => 'goodwill',
            'recipients' => [['id_customer' => 10, 'email' => 'someone@example.test']],
            'title' => 'Merci',
            'message' => 'Merci.',
        ]);
    }

    public function testSend_UnknownButton_IsRefused(): void
    {
        $this->service->expects(self::never())->method('send');

        $this->expectException(InvalidArgumentsException::class);

        $this->call([
            'type' => 'goodwill',
            'recipients' => [['id_customer' => 10]],
            'title' => 'Merci',
            'message' => 'Merci.',
            'button' => 'url',
        ]);
    }

    public function testSend_TooManyRecipients_IsRefused(): void
    {
        $this->service->expects(self::never())->method('send');

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('21 recipients, 20 at most per call.');

        $this->call([
            'type' => 'goodwill',
            'recipients' => array_map(static fn (int $id): array => ['id_customer' => $id], range(1, 21)),
            'title' => 'Merci',
            'message' => 'Merci.',
        ]);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function call(array $arguments): void
    {
        ($this->tool('customer_message_send')->handler)(new Args($arguments), $this->context());
    }

    private function tool(string $name): ToolDefinition
    {
        foreach ((new CustomerMessageTools($this->service))->getTools() as $tool) {
            if ($name === $tool->name) {
                return $tool;
            }
        }

        self::fail($name . ' not registered');
    }

    private function context(): AuthContext
    {
        $effective = [Capability::CUSTOMER_MESSAGES_SEND, Capability::CUSTOMERS_READ, Capability::CART_RULES_READ];

        return new AuthContext(
            new Token(9, 1, 1, 'test', 'mcp_test', $effective, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(4),
            1,
            1,
            new AccessReport($effective, []),
            '127.0.0.1'
        );
    }
}
