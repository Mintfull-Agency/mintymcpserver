<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin;

use Mintfull\MintyMcpServer\Controller\Admin\Compat\BaseAdminController;
use Symfony\Component\HttpFoundation\ParameterBag;

/**
 * Common base of the back-office controllers, on PrestaShop 8 and 9.
 *
 * PrestaShop 9 controllers extend PrestaShopAdminController (context services, trans() with the
 * Symfony argument order); PrestaShop 8 ones extend FrameworkBundleAdminController (legacy context,
 * trans($key, $domain, $parameters)). The methods below give one API over both.
 *
 * Access checks: PrestaShop 9 reads the #[AdminSecurity] / #[DemoRestricted] attributes, PrestaShop 8
 * the @LegacyAdminSecurity / @LegacyDemoRestricted annotations (see Compat/). Every action carries both.
 */
abstract class AbstractAdminController extends BaseAdminController
{
    /**
     * Translation with the Symfony argument order (PrestaShop 9), on both versions.
     *
     * PrestaShop 8 declares trans($key, $domain, array $parameters = []), PrestaShop 9
     * trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string.
     * Untyped parameters and a string return keep this override compatible with both, and the calls
     * stay $this->trans(...), which the back-office translation extractor looks for.
     *
     * The PrestaShop 8 parent's own helpers (flashErrors(), getDemoModeErrorMessage()...) still call
     * trans($key, 'Domain', [...]): a string in second place is the domain, and the arguments are put
     * back in the Symfony order.
     *
     * @param string $id
     * @param array<int|string, mixed>|string $parameters
     * @param string|array<int|string, mixed>|null $domain
     * @param string|null $locale
     */
    protected function trans($id, $parameters = [], $domain = null, $locale = null): string
    {
        if (is_string($parameters)) {
            [$parameters, $domain] = [is_array($domain) ? $domain : [], $parameters];
        }

        // The legacy context holds the Symfony translator on both versions (the PrestaShop 8
        // controller service locator has none).
        return \Context::getContext()->getTranslator()->trans((string) $id, (array) $parameters, is_string($domain) ? $domain : null, $locale);
    }

    /**
     * An array field of the request (checkboxes named "field[]"), [] when absent or not an array.
     *
     * @return array<int|string, mixed>
     */
    protected static function arrayInput(ParameterBag $bag, string $key): array
    {
        return RequestInput::arrayField($bag, $key);
    }

    protected function adminShopContext(): AdminShopContext
    {
        if (self::onPrestaShop9()) {
            // PrestaShop 9 only (ignored in phpstan-ps8.neon).
            return AdminShopContext::fromShopContext($this->getShopContext());
        }

        return AdminShopContext::fromLegacyContext();
    }

    /**
     * Id of the employee logged in the back office, 0 when there is none.
     */
    protected function contextEmployeeId(): int
    {
        if (self::onPrestaShop9()) {
            // PrestaShop 9 only (ignored in phpstan-ps8.neon).
            $employee = $this->getEmployeeContext()->getEmployee();

            return null === $employee ? 0 : (int) $employee->getId();
        }

        $employee = \Context::getContext()->employee;

        return $employee instanceof \Employee ? (int) $employee->id : 0;
    }

    private static function onPrestaShop9(): bool
    {
        // Always true or always false, depending on the core analysed (ignored in phpstan.neon).
        return is_a(BaseAdminController::class, 'PrestaShopBundle\Controller\Admin\PrestaShopAdminController', true);
    }
}
