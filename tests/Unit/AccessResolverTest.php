<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Security\AccessResolver;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\DenialReason;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;
use PHPUnit\Framework\TestCase;

final class AccessResolverTest extends TestCase
{
    public function testResolve_TokenWiderThanProfile_IsCappedByProfile(): void
    {
        $resolver = $this->resolver(
            Capability::cases(),
            [Capability::PRODUCTS_READ, Capability::ORDERS_READ]
        );

        $report = $resolver->resolve(Capability::cases(), new \Employee(), 1);

        self::assertSame([Capability::PRODUCTS_READ, Capability::ORDERS_READ], $report->effective);
        self::assertSame(DenialReason::NOT_ALLOWED_BY_EMPLOYEE_PROFILE, $report->denialFor(Capability::PRODUCTS_DELETE));
    }

    public function testResolve_CapabilityDisabledBySettings_IsDeniedEvenForSuperAdminToken(): void
    {
        $resolver = $this->resolver([Capability::PRODUCTS_READ], Capability::cases());

        $report = $resolver->resolve([Capability::PRODUCTS_READ, Capability::STATS_READ], new \Employee(), 1);

        self::assertTrue($report->allows(Capability::PRODUCTS_READ));
        self::assertSame(DenialReason::DISABLED_BY_ADMINISTRATOR, $report->denialFor(Capability::STATS_READ));
    }

    public function testResolve_ProfileWiderThanToken_IsCappedByToken(): void
    {
        $resolver = $this->resolver(Capability::cases(), Capability::cases());

        $report = $resolver->resolve([Capability::STATS_READ], new \Employee(), 1);

        self::assertSame([Capability::STATS_READ], $report->effective);
        self::assertSame(DenialReason::NOT_GRANTED_TO_TOKEN, $report->denialFor(Capability::PRODUCTS_READ));
    }

    public function testGrantableCapabilities_IsSettingsIntersectProfile(): void
    {
        $resolver = $this->resolver(
            [Capability::PRODUCTS_READ, Capability::PRODUCTS_DELETE],
            [Capability::PRODUCTS_DELETE, Capability::STATS_READ]
        );

        self::assertSame([Capability::PRODUCTS_DELETE], $resolver->grantableCapabilities(new \Employee(), 1));
    }

    public function testResolve_ExtensionRightNotTickedInSettings_IsDisabledByAdministrator(): void
    {
        $right = new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the reports');
        $resolver = $this->extensionResolver($right, [Capability::PRODUCTS_READ], true);

        $report = $resolver->resolve([Capability::PRODUCTS_READ, $right], new \Employee(), 1);

        self::assertFalse($report->allows($right));
        self::assertSame(DenialReason::DISABLED_BY_ADMINISTRATOR, $report->denialFor($right));
    }

    public function testResolve_ExtensionRightAllowedEverywhere_IsEffective(): void
    {
        $right = new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the reports');
        $resolver = $this->extensionResolver($right, [$right], true);

        $report = $resolver->resolve([$right], new \Employee(), 1);

        self::assertSame([$right], $report->effective);
    }

    public function testResolve_ExtensionRightWithoutProfilePermission_IsDeniedByProfile(): void
    {
        $right = new ExtensionRight('mymodule.reports.read', 'AdminMyModuleReports', 'read', 'Read the reports');
        $resolver = $this->extensionResolver($right, [$right], false);

        $report = $resolver->resolve([$right], new \Employee(), 1);

        self::assertSame(DenialReason::NOT_ALLOWED_BY_EMPLOYEE_PROFILE, $report->denialFor($right));
    }

    /**
     * @param list<RightInterface> $allowedBySettings
     */
    private function extensionResolver(ExtensionRight $right, array $allowedBySettings, bool $profileHoldsExtension): AccessResolver
    {
        $catalog = new RightCatalog();
        $catalog->register($right, 'mymodule');

        $settings = $this->createStub(ModuleSettings::class);
        $settings->method('allowedCapabilities')->willReturn($allowedBySettings);
        $checker = $this->createStub(EmployeePermissionChecker::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (\Employee $employee, RightInterface $granted): bool => $granted instanceof Capability || $profileHoldsExtension
        );

        return new AccessResolver($settings, $checker, $catalog);
    }

    /**
     * @param list<Capability> $allowedBySettings
     * @param list<Capability> $grantedByProfile
     */
    private function resolver(array $allowedBySettings, array $grantedByProfile): AccessResolver
    {
        $settings = $this->createStub(ModuleSettings::class);
        $settings->method('allowedCapabilities')->willReturn($allowedBySettings);

        $checker = $this->createStub(EmployeePermissionChecker::class);
        $checker->method('isGranted')->willReturnCallback(
            static fn (\Employee $employee, Capability $capability): bool => in_array($capability, $grantedByProfile, true)
        );

        return new AccessResolver($settings, $checker);
    }
}
