<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Order;

use Mintfull\MintyMcpServer\Order\ReturnStatusBehaviour;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReturnStatusBehaviourTest extends TestCase
{
    /**
     * @param array{string, bool, bool} $expected page, e-mail on a change, lines cancelled by a cancelling status
     */
    #[DataProvider('versions')]
    public function testDetect_EachPrestaShopVersion_ReproducesItsBackOffice(?bool $flagInDatabase, ?bool $flagInEnvironment, bool $handlerSendsEmail, bool $legacyCancels, array $expected): void
    {
        $behaviour = ReturnStatusBehaviour::detect($flagInDatabase, $flagInEnvironment, $handlerSendsEmail, $legacyCancels);

        self::assertSame($expected, [$behaviour->page, $behaviour->sendsEmail(true), $behaviour->cancelsLines(true)]);
    }

    /**
     * @return array<string, array{?bool, ?bool, bool, bool, array{string, bool, bool}}>
     */
    public static function versions(): array
    {
        return [
            // 8.1 and 8.2: no feature flag, the legacy page always e-mails.
            'PrestaShop 8' => [null, null, false, false, ['legacy', true, false]],
            // An environment variable cannot switch a page the core does not route.
            'PrestaShop 8, variable set' => [null, true, false, false, ['legacy', true, false]],
            // 9.0 and 9.1: flag off by default (legacy page), the new page does not e-mail.
            'PrestaShop 9.0, flag off' => [false, null, false, false, ['legacy', true, false]],
            'PrestaShop 9.1, flag on' => [true, null, false, false, ['symfony', false, false]],
            'PrestaShop 9.1, flag on in the database, off in the environment' => [true, false, false, false, ['legacy', true, false]],
            // 9.2: flag on by default, the new page e-mails; the legacy page also cancels the lines.
            'PrestaShop 9.2' => [true, null, true, true, ['symfony', true, false]],
            'PrestaShop 9.2, flag off' => [false, null, true, true, ['legacy', true, true]],
            'PrestaShop 9.2, flag switched on by the environment' => [false, true, true, true, ['symfony', true, false]],
        ];
    }

    public function testSendsEmail_SymfonyPage_OnlyWhenTheStatusChanges(): void
    {
        $behaviour = ReturnStatusBehaviour::detect(true, null, true, true);

        self::assertTrue($behaviour->sendsEmail(true));
        self::assertFalse($behaviour->sendsEmail(false));
    }

    public function testCancelsLines_LegacyPage_OnlyForACancellingStatus(): void
    {
        $behaviour = ReturnStatusBehaviour::detect(false, null, true, true);

        self::assertTrue($behaviour->cancelsLines(true));
        self::assertFalse($behaviour->cancelsLines(false));
    }

    public function testDescribe_SymfonyPageWithoutEmail_SaysTheCustomerIsNotTold(): void
    {
        $description = ReturnStatusBehaviour::detect(true, null, false, false)->describe();

        self::assertSame('symfony', $description['page']);
        self::assertFalse($description['emails_customer_on_status_change']);
        self::assertStringContainsString('without e-mailing', $description['note']);
    }
}
