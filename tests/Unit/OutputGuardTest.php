<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Http\OutputGuard;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

final class OutputGuardTest extends TestCase
{
    public function testDiscard_StrayBlankLine_IsDroppedWithoutWarning(): void
    {
        $level = ob_get_level();
        OutputGuard::start();
        echo "\n";
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::never())->method('warning');

        OutputGuard::discard($logger);

        self::assertSame(0, ob_get_level());
        // PHPUnit's own buffer was closed by discard(): give it back.
        while (ob_get_level() < $level) {
            ob_start();
        }
    }

    public function testDiscard_PrintedText_IsDroppedAndLogged(): void
    {
        $level = ob_get_level();
        OutputGuard::start();
        echo 'Notice: something went wrong';
        $logger = $this->createMock(ModuleLogger::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('Unexpected output'),
            self::callback(static fn (array $context): bool => str_contains($context['excerpt'], 'Notice') && $context['bytes'] > 0)
        );

        OutputGuard::discard($logger);

        self::assertSame(0, ob_get_level());
        while (ob_get_level() < $level) {
            ob_start();
        }
    }
}
