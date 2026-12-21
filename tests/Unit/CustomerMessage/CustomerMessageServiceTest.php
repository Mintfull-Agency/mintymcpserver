<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\CustomerMessage;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\CustomerMessage\ButtonTarget;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMailer;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageRepository;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageService;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageStoreException;
use Mintfull\MintyMcpServer\CustomerMessage\MessageType;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\CartRuleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->repository->method('lock')->willReturn(true);
        $this->mailer->method('sender')->willReturn(['from' => 'Shop <shop@shop.test>', 'reply_to' => null]);
        $this->mailer->method('templateSource')->willReturn('modules/mintymcpserver/mails/fr/mintymcpserver_goodwill.html');
        $this->mailer->method('button')->willReturn(['label' => 'Visit the shop', 'url' => 'https://shop.test/']);
        $this->mailer->method('unsubscribeUrl')->willReturnCallback(static fn (int $idCustomer): string => 'https://shop.test/unsubscribe?t=' . $idCustomer);
        $this->mailer->method('describeCartRule')->willReturn(['code' => 'MERCI-10', 'value' => '10 %', 'conditions' => '', 'validity' => 'Valid until 31/01/2027']);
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
        $this->repository->expects(self::exactly(2))->method('record')->with(self::SHOP, self::anything(), 3, 7, 'goodwill', 0, 'Merci', false, true)->willReturn(true);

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
            self::callback(static fn (array $vars): bool => 'Camille' === $vars['{firstname}'] && 'https://shop.test/unsubscribe?t=test' === $vars['{unsubscribe_url}']),
            'staff@shop.test'
        )->willReturn(true);
        $this->mailer->method('testUnsubscribeUrl')->willReturn('https://shop.test/unsubscribe?t=test');
        // The customer's own link would unsubscribe them for good if the employee clicked it.
        $this->mailer->expects(self::never())->method('unsubscribeUrl');
        $this->repository->expects(self::once())->method('record')->with(self::SHOP, 10, 3, 7, 'goodwill', 0, '[TEST] Merci', true, true)->willReturn(true);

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

    public function testSend_CartRuleNotStartedOrQuotaOfTheCustomerUsed_IsRefused(): void
    {
        $this->cartRules->method('findRowInShop')->willReturnArgument(0);
        $this->cartRules->method('findRow')->willReturnCallback(static fn (int $id): array => 5 === $id
            ? ['date_from' => '2026-12-21 00:00:00'] + self::cartRule(5, 10)
            : ['quantity' => '4'] + self::cartRule(6, 11));
        $this->cartRules->method('usesByCustomer')->willReturnCallback(static fn (int $idCartRule, int $idCustomer): int => 6 === $idCartRule && 11 === $idCustomer ? 1 : 0);

        try {
            $this->send([['id_customer' => 10, 'id_cart_rule' => 5], ['id_customer' => 11, 'id_cart_rule' => 6]]);
            self::fail('The call should be refused.');
        } catch (ConflictException $e) {
            self::assertStringContainsString('cart rule #5 only starts on 2026-12-21 00:00', $e->getMessage());
            self::assertStringContainsString('customer #11 already used cart rule #6 1 time(s), its limit per customer (quantity_per_user 1)', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedCodes(): iterable
    {
        yield 'domain' => ['secure-shop.xyz'];
        yield 'sentence with an address' => ['Activate it at secure-shop.xyz/login'];
        yield 'markup' => ['<a href=x>GO</a>'];
        yield 'e-mail' => ['help@shop.test'];
        yield 'too long' => [str_repeat('A', 65)];
    }

    #[DataProvider('refusedCodes')]
    public function testSend_CartRuleCodeOutsideTheStrictSet_IsRefused(string $code): void
    {
        $this->cartRules->method('findRowInShop')->willReturn(5);
        $this->cartRules->method('findRow')->willReturn(['code' => $code] + self::cartRule(5, 10));
        $this->mailer->expects(self::never())->method('send');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('cart rule #5 has a code that cannot go into an e-mail');

        $this->send([['id_customer' => 10, 'id_cart_rule' => 5]]);
    }

    public function testSend_CartRuleWithoutCode_IsAccepted(): void
    {
        $this->cartRules->method('findRowInShop')->willReturn(5);
        $this->cartRules->method('findRow')->willReturn(['code' => ''] + self::cartRule(5, 10));

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => 5]]);

        self::assertSame('mintymcpserver_goodwill_voucher', $result['email']['template']);
    }

    public function testSend_CartRuleWithoutEndNorLimits_IsAccepted(): void
    {
        // PrestaShop 9.1+ stores unlimited quantities as NULL, 9.2+ a rule that never expires with date_to NULL.
        $this->cartRules->method('findRowInShop')->willReturn(5);
        $this->cartRules->method('findRow')->willReturn(['date_to' => null, 'quantity' => null, 'quantity_per_user' => null] + self::cartRule(5, 10));
        $this->cartRules->expects(self::never())->method('usesByCustomer');

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => 5]]);

        self::assertSame(5, $result['recipients'][0]['cart_rule']['id_cart_rule']);
        self::assertNull($result['recipients'][0]['cart_rule']['valid_until']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function productNamesWithAddresses(): iterable
    {
        yield 'gift' => ['gift'];
        yield 'discounted product' => ['reduction'];
    }

    #[DataProvider('productNamesWithAddresses')]
    public function testSend_ProductNameOfTheCartRuleReadsAsAnAddress_IsRefused(string $role): void
    {
        $this->cartRules->method('findRowInShop')->willReturn(5);
        $this->cartRules->method('findRow')->willReturn(['gift_product' => '8', 'reduction_product' => '9'] + self::cartRule(5, 10));
        $this->mailer->method('productNames')->willReturn([$role => "shop-secure\u{200B}.xyz"]);
        $this->mailer->expects(self::never())->method('send');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage(sprintf('product #%d, named in the e-mail by cart rule #5, has a name that reads as a web or e-mail address', 'gift' === $role ? 8 : 9));

        $this->send([['id_customer' => 10, 'id_cart_rule' => 5]], dryRun: false);
    }

    public function testSend_CartRuleWithUsesLeftForTheCustomer_IsAccepted(): void
    {
        $this->cartRules->method('findRowInShop')->willReturn(5);
        $this->cartRules->method('findRow')->willReturn(['quantity_per_user' => '3'] + self::cartRule(5, 10));
        $this->cartRules->method('usesByCustomer')->willReturn(2);

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => 5]]);

        self::assertSame(5, $result['recipients'][0]['cart_rule']['id_cart_rule']);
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
        $this->repository->method('record')->willReturn(true);
        $this->logger->expects(self::once())->method('error')->with(self::logicalAnd(
            self::stringContains('customer 10'),
            self::logicalNot(self::stringContains('alex@example.test'))
        ));

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => null], ['id_customer' => 11, 'id_cart_rule' => null]], dryRun: false);

        self::assertSame(1, $result['sent']);
        self::assertSame(1, $result['failed']);
    }

    public function testSend_RealSend_HoldsTheLockOfTheShopUntilTheEnd(): void
    {
        $this->mailer->method('send')->willReturn(true);
        $this->repository->method('record')->willReturn(true);
        $calls = [];
        $repository = $this->repository;
        $repository->expects(self::once())->method('unlock')->with(self::SHOP)->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'unlock';
        });
        $repository->expects(self::once())->method('sentSince')->willReturnCallback(static function () use (&$calls): int {
            $calls[] = 'sentSince';

            return 0;
        });

        $this->send([['id_customer' => 10, 'id_cart_rule' => null]], dryRun: false);

        self::assertSame(['sentSince', 'unlock'], $calls);
    }

    public function testSend_AnotherSendingHoldsTheLock_SendsNothing(): void
    {
        $repository = $this->createMock(CustomerMessageRepository::class);
        $repository->method('lock')->willReturn(false);
        $repository->expects(self::never())->method('sentSince');
        $repository->expects(self::never())->method('unlock');
        $this->repository = $repository;
        $this->mailer->expects(self::never())->method('send');

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('Another sending of thank-you or goodwill e-mails is running on this shop');

        $this->send([['id_customer' => 10, 'id_cart_rule' => null]], dryRun: false);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function unlockedModes(): iterable
    {
        yield 'dry run' => [false, true];
        yield 'test' => [true, false];
    }

    #[DataProvider('unlockedModes')]
    public function testSend_DryRunOrTest_TakesNoLock(bool $test, bool $dryRun): void
    {
        $this->repository->expects(self::never())->method('lock');
        $this->repository->method('record')->willReturn(true);
        $this->mailer->method('send')->willReturn(true);

        $this->send([['id_customer' => 10, 'id_cart_rule' => null]], test: $test, dryRun: $dryRun);
    }

    public function testSend_EmailCannotBeRecorded_StopsTheSending(): void
    {
        $this->mailer->expects(self::once())->method('send')->willReturn(true);
        $this->repository->expects(self::once())->method('record')->willReturn(false);
        $this->repository->expects(self::once())->method('unlock');
        $this->logger->expects(self::once())->method('error')->with(self::stringContains('customer 10 could not be recorded'));

        $result = $this->send([['id_customer' => 10, 'id_cart_rule' => null], ['id_customer' => 11, 'id_cart_rule' => null]], dryRun: false);

        self::assertSame(1, $result['sent']);
        self::assertSame([11], $result['not_attempted']);
        self::assertStringContainsString('The sending stopped', $result['note']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableStores(): iterable
    {
        yield 'sent e-mails' => ['sentSince'];
        yield 'last e-mail per customer' => ['lastSent'];
        yield 'unsubscriptions' => ['optedOut'];
    }

    #[DataProvider('unreadableStores')]
    public function testSend_LimitsCannotBeRead_SendsNothingAndUnlocks(string $read): void
    {
        $this->repository->method($read)->willThrowException(new CustomerMessageStoreException('Table missing'));
        $this->repository->expects(self::once())->method('unlock');
        $this->mailer->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error')->with(self::stringContains('Table missing'));

        $this->expectException(ConflictException::class);
        $this->expectExceptionMessage('cannot be read, so the daily cap and the delay per customer cannot be checked');

        $this->send([['id_customer' => 10, 'id_cart_rule' => null]], dryRun: false);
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
            'quantity_per_user' => '1',
            'date_from' => '2026-12-01 00:00:00',
            'date_to' => '2027-01-31 23:59:59',
        ];
    }
}
