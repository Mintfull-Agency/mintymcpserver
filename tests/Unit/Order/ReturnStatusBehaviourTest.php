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
    public function testDetect_EachPrestaShopVersion_ReproducesItsBackOffice(?bool $flag, bool $handlerSendsEmail, bool $legacyCancels, array $expected): void
    {
        $behaviour = ReturnStatusBehaviour::detect($flag, $handlerSendsEmail, $legacyCancels);

        self::assertSame($expected, [$behaviour->page, $behaviour->sendsEmail(), $behaviour->cancelsLines(true)]);
    }

    /**
     * @return array<string, array{?bool, bool, bool, array{string, bool, bool}}>
     */
    public static function versions(): array
    {
        return [
            // 8.1 and 8.2: no feature flag, the legacy page always e-mails.
            'PrestaShop 8' => [null, false, false, ['legacy', true, false]],
            // 9.0 and 9.1: flag off by default (legacy page), the new page does not e-mail.
            'PrestaShop 9.0, flag off' => [false, false, false, ['legacy', true, false]],
            'PrestaShop 9.1, flag on' => [true, false, false, ['symfony', false, false]],
            // 9.2: flag on by default, the new page e-mails; the legacy page also cancels the lines.
            'PrestaShop 9.2' => [true, true, true, ['symfony', true, false]],
            'PrestaShop 9.2, flag off' => [false, true, true, ['legacy', true, true]],
        ];
    }

    public function testCancelsLines_LegacyPage_OnlyForACancellingStatus(): void
    {
        $behaviour = ReturnStatusBehaviour::detect(false, true, true);

        self::assertTrue($behaviour->cancelsLines(true));
        self::assertFalse($behaviour->cancelsLines(false));
    }

    public function testDescribe_SymfonyPageWithoutEmail_SaysTheCustomerIsNotTold(): void
    {
        $description = ReturnStatusBehaviour::detect(true, false, false)->describe();

        self::assertSame('symfony', $description['page']);
        self::assertFalse($description['emails_customer_on_status_change']);
        self::assertStringContainsString('without e-mailing', $description['note']);
    }
}
