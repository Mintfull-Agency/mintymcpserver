<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerService;

use Mintfull\MintyMcpServer\CustomerService\CustomerThreadService;
use Mintfull\MintyMcpServer\CustomerService\ThreadFilter;
use Mintfull\MintyMcpServer\CustomerService\ThreadStatus;
use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Mcp\Compact\ToolSearch;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Tool\CustomerServiceTools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class CustomerServiceToolsTest extends TestCase
{
    private CustomerThreadService&MockObject $service;

    protected function setUp(): void
    {
        $this->service = $this->createMock(CustomerThreadService::class);
    }

    /**
     * @return iterable<string, array{string, Capability, list<Capability>, bool}>
     */
    public static function expectedRights(): iterable
    {
        yield 'list' => ['customer_threads_list', Capability::CUSTOMER_SERVICE_READ, [], true];
        yield 'get' => ['customer_thread_get', Capability::CUSTOMER_SERVICE_READ, [Capability::PERSONAL_DATA_READ], true];
        yield 'reply' => ['customer_thread_reply', Capability::CUSTOMER_SERVICE_REPLY, [Capability::CUSTOMER_SERVICE_UPDATE, Capability::CUSTOMER_SERVICE_READ, Capability::PERSONAL_DATA_READ], false];
        yield 'note' => ['customer_thread_add_note', Capability::CUSTOMER_SERVICE_UPDATE, [Capability::CUSTOMER_SERVICE_READ], false];
        yield 'update' => ['customer_thread_update', Capability::CUSTOMER_SERVICE_UPDATE, [Capability::CUSTOMER_SERVICE_READ], false];
        yield 'contacts' => ['customer_service_contacts_list', Capability::CUSTOMER_SERVICE_READ, [], true];
    }

    /**
     * @param list<Capability> $alsoRequires
     */
    #[DataProvider('expectedRights')]
    public function testGetTools_EachTool_HasItsRights(string $name, Capability $capability, array $alsoRequires, bool $readOnly): void
    {
        $tool = $this->tool($name);

        self::assertSame([$capability, $alsoRequires, $readOnly], [$tool->capability, $tool->alsoRequires, $tool->readOnly]);
    }

    public function testGetTools_Writes_AreNeverRecordedInTheHistory(): void
    {
        foreach (['customer_thread_reply', 'customer_thread_add_note', 'customer_thread_update'] as $name) {
            self::assertFalse(UndoPolicy::records($this->tool($name)), $name);
        }
    }

    public function testGetTools_ReplyAndNote_AreNotIdempotentAndDoNotLogTheirTexts(): void
    {
        foreach (['customer_thread_reply', 'customer_thread_add_note'] as $name) {
            $tool = $this->tool($name);
            self::assertSame([false, false], [$tool->idempotent, $tool->logArguments], $name);
        }
    }

    public function testGetTools_Arguments_AreSnakeCase(): void
    {
        foreach ($this->tools()->getTools() as $tool) {
            foreach (array_keys($tool->properties) as $property) {
                self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $property, $tool->name);
            }
        }
    }

    public function testList_Filters_AreTurnedIntoAThreadFilter(): void
    {
        $this->service->expects(self::once())->method('search')
            ->with(
                self::callback(static fn (ThreadFilter $filter): bool => [ThreadStatus::OPEN, ThreadStatus::PENDING1] === $filter->statuses
                    && true === $filter->awaitingReply && null === $filter->unread && 2 === $filter->idContact && 1 === $filter->idLang
                    && '2026-11-01 00:00:00' === $filter->from && '2026-11-30 23:59:59' === $filter->to && 12 === $filter->idOrder),
                1,
                1,
                10,
                0,
                false
            )
            ->willReturn(['threads' => []]);

        $this->call('customer_threads_list', [
            'status' => ['open', 'pending1', 'open'],
            'awaiting_reply' => true,
            'id_contact' => 2,
            'language' => 'fr',
            'last_activity_from' => '2026-11-01',
            'last_activity_to' => '2026-11-30',
            'id_order' => 12,
            'limit' => 10,
        ]);
    }

    public function testList_UnknownStatus_IsRefused(): void
    {
        $this->service->expects(self::never())->method('search');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('customer_threads_list', ['status' => ['solved']]);
    }

    public function testList_EmailFilterWithoutPersonalData_IsRefused(): void
    {
        $this->service->expects(self::never())->method('search');

        $this->expectException(ForbiddenException::class);

        $this->call('customer_threads_list', ['email' => 'jane@example.test']);
    }

    public function testList_EmailFilterWithPersonalData_IsPassed(): void
    {
        $this->service->expects(self::once())->method('search')
            ->with(self::callback(static fn (ThreadFilter $filter): bool => 'jane@example.test' === $filter->email), 1, 1, 20, 0, true)
            ->willReturn(['threads' => []]);

        $this->call('customer_threads_list', ['email' => ' jane@example.test '], true);
    }

    public function testGet_OrderSummary_FollowsTheOrdersRight(): void
    {
        $this->service->expects(self::once())->method('get')->with(7, 1, 1, 50, true, true)->willReturn([]);

        $this->call('customer_thread_get', ['id_customer_thread' => 7], true, [Capability::ORDERS_READ]);
    }

    public function testReply_Defaults_AreADryRunWithoutSignature(): void
    {
        $this->service->expects(self::once())->method('reply')
            ->with(7, 'Hello', false, true, 1, 1, 0, '127.0.0.1', true)
            ->willReturn(['dry_run' => true]);

        $this->call('customer_thread_reply', ['id_customer_thread' => 7, 'message' => 'Hello'], true);
    }

    public function testReply_Confirmed_PassesTheChoices(): void
    {
        $this->service->expects(self::once())->method('reply')
            ->with(7, 'Hello', true, false, 1, 1, 0, '127.0.0.1', true)
            ->willReturn(['dry_run' => false]);

        $this->call('customer_thread_reply', ['id_customer_thread' => 7, 'message' => 'Hello', 'append_signature' => true, 'dry_run' => false], true);
    }

    public function testUpdate_StatusAndRead_ArePassed(): void
    {
        $this->service->expects(self::once())->method('update')->with(7, ThreadStatus::CLOSED, true, 1, 1)->willReturn([]);

        $this->call('customer_thread_update', ['id_customer_thread' => 7, 'status' => 'closed', 'read' => true]);
    }

    public function testUpdate_ReadOnly_PassesNoStatus(): void
    {
        $this->service->expects(self::once())->method('update')->with(7, null, false, 1, 1)->willReturn([]);

        $this->call('customer_thread_update', ['id_customer_thread' => 7, 'read' => false]);
    }

    public function testUpdate_UnknownStatus_IsRefused(): void
    {
        $this->service->expects(self::never())->method('update');

        $this->expectException(InvalidArgumentsException::class);

        $this->call('customer_thread_update', ['id_customer_thread' => 7, 'status' => 'archived']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function searches(): iterable
    {
        yield 'french reply' => ['répondre au message du client', 'customer_thread_reply'];
        yield 'french list' => ['messages clients non lus', 'customer_threads_list'];
        yield 'english status' => ['close a customer thread', 'customer_thread_update'];
        yield 'private note' => ['note privée service client', 'customer_thread_add_note'];
    }

    #[DataProvider('searches')]
    public function testCompactSearch_Query_FindsTheTool(string $query, string $expected): void
    {
        $results = (new ToolSearch())->search($query, $this->tools()->getTools(), 2);

        self::assertContains($expected, array_map(static fn (array $result): string => $result['tool']->name, $results));
    }

    public function testCapabilities_MapToTheCustomerServicePage(): void
    {
        self::assertSame('ROLE_MOD_TAB_ADMINCUSTOMERTHREADS_READ', Capability::CUSTOMER_SERVICE_READ->psRole());
        self::assertSame('ROLE_MOD_TAB_ADMINCUSTOMERTHREADS_UPDATE', Capability::CUSTOMER_SERVICE_UPDATE->psRole());
        self::assertSame('ROLE_MOD_TAB_ADMINCUSTOMERTHREADS_CREATE', Capability::CUSTOMER_SERVICE_REPLY->psRole());
    }

    public function testCapabilities_OnlyTheFullPresetHoldsThem(): void
    {
        $presets = Capability::presets();
        foreach ([Capability::CUSTOMER_SERVICE_READ, Capability::CUSTOMER_SERVICE_UPDATE, Capability::CUSTOMER_SERVICE_REPLY] as $right) {
            self::assertNotContains($right, $presets['read'], $right->value);
            self::assertNotContains($right, $presets['catalog'], $right->value);
            self::assertContains($right, $presets['full'], $right->value);
            self::assertSame('customer_service', $right->group());
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<Capability> $extra
     *
     * @return array<string, mixed>
     */
    private function call(string $name, array $arguments, bool $canReadPersonalData = false, array $extra = []): array
    {
        $result = ($this->tool($name)->handler)(new Args($arguments), $this->context($canReadPersonalData, $extra));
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

    private function tools(): CustomerServiceTools
    {
        $languages = $this->createStub(LanguageResolver::class);
        $languages->method('resolveIdLang')->willReturn(1);

        return new CustomerServiceTools($this->service, $languages);
    }

    /**
     * @param list<Capability> $extra
     */
    private function context(bool $canReadPersonalData, array $extra): AuthContext
    {
        $effective = array_merge([Capability::CUSTOMER_SERVICE_READ, Capability::CUSTOMER_SERVICE_UPDATE, Capability::CUSTOMER_SERVICE_REPLY], $extra);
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
