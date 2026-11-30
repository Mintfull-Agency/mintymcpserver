<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Security;

use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\DenialReason;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use PHPUnit\Framework\TestCase;

final class AccessReportTest extends TestCase
{
    public function testAllows_ExtensionRightFromAnotherInstance_IsComparedByIdentifier(): void
    {
        $report = new AccessReport([new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read')], []);

        self::assertTrue($report->allows(new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read')));
        self::assertFalse($report->allows(new ExtensionRight('mymodule.reports.write', 'AdminMyModuleReports', 'update', 'Write')));
        self::assertFalse($report->allows(Capability::PRODUCTS_READ));
    }

    public function testDenialFor_ExtensionRight_IsFoundByIdentifier(): void
    {
        $report = new AccessReport([Capability::PRODUCTS_READ], ['mymodule.reports.read' => DenialReason::DISABLED_BY_ADMINISTRATOR]);

        self::assertTrue($report->allows(Capability::PRODUCTS_READ));
        self::assertSame(
            DenialReason::DISABLED_BY_ADMINISTRATOR,
            $report->denialFor(new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read'))
        );
    }
}
