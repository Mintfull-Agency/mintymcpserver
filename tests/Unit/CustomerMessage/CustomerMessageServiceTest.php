<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerMessage;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\CustomerMessage\ButtonTarget;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMailer;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageRepository;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageService;
use Mintfull\MintyMcpServer\CustomerMessage\MessageType;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\CartRuleRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class CustomerMessageServiceTest extends TestCase
{
    private const SHOP = 1;
    private const EMPLOYEE = ['id' => 3, 'email' => 'staff@shop.test', 'firstname' => 'Camille', 'lastname' => 'Staff'];

    private CustomerMessageRepository&MockObject $repository;
    private CartRuleRepository&MockObject $cartRules;
    private CustomerMailer&MockObject $mailer;
    private ModuleSettings&MockObject $settings;
    private ModuleLogger&MockObject $logger;

    /** @var array<int, array<string, mixed>> */
    private array $customers = [];

    protected function setUp(): void
    {
        $this->repository = $this->createMock(CustomerMessageRepository::class);
        $this->cartRules = $this->createMock(CartRuleRepository::class);
        $this->mailer = $this->createMock(CustomerMailer::class);
        $this->settings = $this->createMock(ModuleSettings::class);
        $this->logger = $this->createMock(ModuleLogger::class);

        $this->settings->method('messagesDailyCap')->willReturn(50);
        $this->settings->method('messagesCooldownDays')->willReturn(7);
        $this->customers = [
            10 => self::customer(10, 'Alex'),
            11 => self::customer(11, 'Sam'),
        ];
        $this->repository->method('customers')->willReturnCallback(fn (array $ids): array => array_intersect_key($this->customers, array_flip($ids)));
        $this->repository->method('isProductVisible')->willReturn(true);
        $this->mailer->method('sender')->willReturn(['from' => 'Shop <shop@shop.test>', 'reply_to' => null]);
        $this->mailer->method('templateSource')->willReturn('modules/mintymcpserver/mails/fr/mintymcpserver_goodwill.html');
        $this->mailer->method('button')->willReturn(['label' => 'Visit the shop', 'url' => 'https://shop.test/']);
        $this->mailer->method('unsubscribeUrl')->willReturnCallback(static fn (int $idCustomer): string => 'https://shop.test/unsubscribe?t=' . $idCustomer);
        $this->mailer->method('describeCartRule')->willReturn(['code' => 'MERCI-10', 'value' => '10 %', 'conditions' => '', 'valid_until' => '31/01/2027']);
    }

    public function testSend_DryRunByDefault_SendsNothingAndShowsTheEmail(): void
    {
        $this->mailer->expects(self::never())->method('send');
        $this->repository->expects(self::never())->method('record');

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => null]]);

        self::assertTrue($result['dry_run']);
        self::assertSame('mintymcpserver_goodwill', $result['email']['template']);
        self::assertStringContainsString('Merci & à bientôt', $result['email']['preview_for_first_recipient']);
        self::assertSame('a***@e***.test', $result['recipients'][0]['email']);
        self::assertSame(50, $result['limits']['left']);
    }

    public function testSend_RealSend_EscapesValuesAndRecordsEachEmail(): void
    {
        $this->customers[10]['firstname'] = 'Alex & <Co>';
        $sent = [];
        $this->mailer->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (string $template, string $subject, array $vars, string $to) use (&$sent): bool {
                $sent[] = [$template, $subject, $vars, $to];

                return true;
            }
        );
        $this->repository->expects(self::exactly(2))->method('record')->with(self::SHOP, self::anything(), 3, 7, 'goodwill', 0, 'Merci', false, true);

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => null], ['id_customer' => 11, 'id_cart_rule' => null]], dryRun: false);

        self::assertSame(2, $result['sent']);
        self::assertSame('Alex &amp; &lt;Co&gt;', $sent[0][2]['{firstname}']);
        self::assertSame('Merci &amp; à bientôt', $sent[0][2]['{message}']);
        self::assertSame('https://shop.test/unsubscribe?t=10', $sent[0][2]['{unsubscribe_url}']);
        self::assertSame('alex@example.test', $sent[0][3]);
    }

    public function testSend_Test_SendsOnlyToTheEmployee(): void
    {
        $this->mailer->expects(self::once())->method('send')->with(
            'mintymcpserver_goodwill',
            '[TEST] Merci',
            self::callback(static fn (array $vars): bool => 'Camille' === $vars['{firstname}']),
            'staff@shop.test'
        )->willReturn(true);
        $this->repository->expects(self::once())->method('record')->with(self::SHOP, 10, 3, 7, 'goodwill', 0, '[TEST] Merci', true, true);

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => null], ['id_customer' => 11, 'id_cart_rule' => null]], test: true, dryRun: false);

        self::assertTrue($result['test']);
        self::assertTrue($result['sent']);
    }

    public function testSend_OneRecipientUnsubscribedOrInCooldown_RefusesTheWholeCall(): void
    {
        $this->repository->method('optedOut')->willReturn([10]);
        $this->repository->method('lastSent')->willReturn([11 => '2026-12-12 10:00:00']);
        $this->mailer->expects(self::never())->method('send');

        try {
            $this->send([['id_customer' => 10, 'id_cart_rule' => null], ['id_customer' => 11, 'id_cart_rule' => null]], dryRun: false);
            self::fail('The call should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('customer #10 asked not to get these e-mails any more', $e->getMessage());
            self::assertStringContainsString('customer #11 already got one on 2026-12-12 10:00:00: not before 2026-12-19 10:00', $e->getMessage());
        }
    }

    public function testSend_CartRuleOfAnotherCustomer_IsRefused(): void
    {
        $this->cartRules->method('findRowInShop')->willReturn(5);
        $this->cartRules->method('findRow')->willReturn(self::cartRule(5, 99));

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('cart rule #5 is not reserved to customer #10');

        $this->send([['id_customer' => 10, 'id_cart_rule' => 5]]);
    }

    public function testSend_ExpiredOrUsedUpCartRule_IsRefused(): void
    {
        $this->cartRules->method('findRowInShop')->willReturnArgument(0);
        $this->cartRules->method('findRow')->willReturnCallback(static fn (int $id): array => 5 === $id
            ? ['date_to' => '2026-12-01 00:00:00'] + self::cartRule(5, 10)
            : ['quantity' => 0] + self::cartRule(6, 11));

        try {
            $this->send([['id_customer' => 10, 'id_cart_rule' => 5], ['id_customer' => 11, 'id_cart_rule' => 6]]);
            self::fail('The call should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('cart rule #5 has expired', $e->getMessage());
            self::assertStringContainsString('cart rule #6 has no use left', $e->getMessage());
        }
    }

    public function testSend_WithTheirCartRule_UsesTheVoucherTemplate(): void
    {
        $this->cartRules->method('findRowInShop')->willReturn(5);
        $this->cartRules->method('findRow')->willReturn(self::cartRule(5, 10));

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => 5]]);

        self::assertSame('mintymcpserver_goodwill_voucher', $result['email']['template']);
        self::assertSame('MERCI-10', $result['recipients'][0]['cart_rule']['code']);
    }

    public function testSend_MixedCartRules_IsRefused(): void
    {
        $this->cartRules->method('findRowInShop')->willReturn(5);
        $this->cartRules->method('findRow')->willReturn(self::cartRule(5, 10));

        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Some recipients have a cart rule and others do not.');

        $this->send([['id_customer' => 10, 'id_cart_rule' => 5], ['id_customer' => 11, 'id_cart_rule' => null]]);
    }

    public function testSend_GuestWithVouchersButton_IsRefused(): void
    {
        $this->customers[10]['is_guest'] = '1';

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('customer #10 is a guest');

        $this->send([['id_customer' => 10, 'id_cart_rule' => null]], button: ButtonTarget::ACCOUNT_VOUCHERS);
    }

    public function testSend_OverDailyCap_IsRefusedButATestIsNot(): void
    {
        $this->repository->method('sentSince')->willReturn(50);
        $this->mailer->method('send')->willReturn(true);

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => null]], test: true, dryRun: false);
        self::assertTrue($result['sent']);

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('would go over the limit of the shop');
        $this->send([['id_customer' => 10, 'id_cart_rule' => null]], dryRun: false);
    }

    public function testSend_DuplicateRecipient_IsRefused(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Customer #10 is twice in recipients.');

        $this->send([['id_customer' => 10, 'id_cart_rule' => null], ['id_customer' => 10, 'id_cart_rule' => null]]);
    }

    public function testSend_ProductButtonWithHiddenProduct_IsRefused(): void
    {
        $repository = $this->createMock(CustomerMessageRepository::class);
        $repository->method('isProductVisible')->willReturn(false);
        $this->repository = $repository;

        $this->expectException(NotFoundException::class);

        $this->send([['id_customer' => 10, 'id_cart_rule' => null]], button: ButtonTarget::PRODUCT, idProduct: 4);
    }

    public function testSend_MailerThrows_LogsWithoutTheAddressAndGoesOn(): void
    {
        $this->mailer->method('send')->willReturnCallback(static function (string $template, string $subject, array $vars, string $to): bool {
            if ('alex@example.test' === $to) {
                throw new \RuntimeException('Expected response code 250 for alex@example.test');
            }

            return true;
        });
        $this->logger->expects(self::once())->method('error')->with(self::logicalAnd(
            self::stringContains('customer 10'),
            self::logicalNot(self::stringContains('alex@example.test'))
        ));

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => null], ['id_customer' => 11, 'id_cart_rule' => null]], dryRun: false);

        self::assertSame(1, $result['sent']);
        self::assertSame(1, $result['failed']);
    }

    /**
     * @param list<array{id_customer: int, id_cart_rule: ?int}> $recipients
     *
     * @return array<string, mixed>
     */
    private function send(array $recipients, bool $test = false, bool $dryRun = true, ButtonTarget $button = ButtonTarget::SHOP, ?int $idProduct = null): array
    {
        $service = new CustomerMessageService(
            $this->repository,
            $this->cartRules,
            $this->mailer,
            $this->settings,
            $this->logger,
            new \DateTimeImmutable('2026-12-14 09:00:00')
        );

        return $service->send(MessageType::GOODWILL, $recipients, 'Merci', 'Merci & à bientôt', $button, $idProduct, $test, $dryRun, self::SHOP, self::EMPLOYEE, 7, false);
    }

    /**
     * @return array<string, mixed>
     */
    private static function customer(int $id, string $firstname): array
    {
        return [
            'id_customer' => (string) $id,
            'firstname' => $firstname,
            'lastname' => 'Test',
            'email' => strtolower($firstname) . '@example.test',
            'id_lang' => '1',
            'iso_code' => 'fr',
            'newsletter' => '1',
            'optin' => '0',
            'active' => '1',
            'is_guest' => '0',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function cartRule(int $id, int $idCustomer): array
    {
        return [
            'id_cart_rule' => (string) $id,
            'id_customer' => (string) $idCustomer,
            'code' => 'MERCI-10',
            'active' => '1',
            'quantity' => '1',
            'date_to' => '2027-01-31 23:59:59',
        ];
    }
}
