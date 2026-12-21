<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CustomerMessage;

/**
 * What a message needs from PrestaShop: the shop links, the cart rule described in the customer's
 * language, the template file Mail::Send will pick, and the sending itself.
 *
 * Sending goes through Mail::Send with the module mails folder, so everything a shop has done to
 * its e-mails applies: the template copied into the theme (themes/<theme>/modules/mintymcpserver/
 * mails/<iso>/, then the parent theme, then the module), the e-mail hooks of other modules
 * (actionEmailSendBefore, actionEmailAddBeforeContent / AfterContent, actionGetExtraMailTemplateVars,
 * actionMailAlterMessageBeforeSend), an override of the Mail class, the shop logo, colour, sender
 * and mail server. Kept apart from CustomerMessageService so the decisions can be tested without
 * PrestaShop.
 */
class CustomerMailer
{
    /** Token of the unsubscribe link in test e-mails: not a customer token, it unsubscribes nobody. */
    public const TEST_UNSUBSCRIBE_TOKEN = 'test';
    public const MODULE_NAME = 'mintymcpserver';
    public const TRANSLATION_DOMAIN = 'Modules.Mintymcpserver.Shop';

    /**
     * Where Mail::Send will read this template for this language, relative to the shop root:
     * the theme copy when there is one, else the module file. Null when no file exists for this
     * language (Mail::Send then uses the shop default language, then English).
     */
    public function templateSource(string $template, string $iso, int $idShop): ?string
    {
        $shop = new \Shop($idShop);
        $isoTemplate = $iso . '/' . $template;
        try {
            // Protected in the core (1.7.8 to 9): read through reflection rather than copying the
            // order of the folders, which would drift from the core one day.
            $method = new \ReflectionMethod(\Mail::class, 'getTemplateBasePath');
            $method->setAccessible(true);
            $base = (string) $method->invoke(null, $isoTemplate, self::MODULE_NAME, $shop->theme);
        } catch (\ReflectionException) {
            $base = _PS_MODULE_DIR_ . self::MODULE_NAME . '/mails/';
        }
        if ('' === $base || (!is_file($base . $isoTemplate . '.html') && !is_file($base . $isoTemplate . '.txt'))) {
            return null;
        }

        return ltrim(str_replace(rtrim(_PS_ROOT_DIR_, '/'), '', rtrim($base, '/')), '/') . '/' . $isoTemplate;
    }

    /**
     * The cart rule as the customer will read it, in their language.
     *
     * @param array<string, mixed> $row cart_rule row
     *
     * @return array{code: ?string, value: string, conditions: string, validity: string}
     */
    public function describeCartRule(array $row, bool $hasProductRestrictions, int $idLang): array
    {
        $locale = $this->locale($idLang);
        $names = $this->productNames($row, $idLang);
        $benefits = [];
        $percent = (float) $row['reduction_percent'];
        $amount = (float) $row['reduction_amount'];
        if ($percent > 0) {
            $benefits[] = $this->trans('%percent% off', ['%percent%' => $this->number($percent) . ' %'], $locale);
        }
        if ($amount > 0) {
            $benefits[] = $this->trans(
                (int) $row['reduction_tax'] ? '%amount% off (tax incl.)' : '%amount% off (tax excl.)',
                ['%amount%' => $this->price($amount, (int) $row['reduction_currency'], $idLang)],
                $locale
            );
        }
        if ((int) $row['free_shipping']) {
            $benefits[] = $this->trans('Free shipping', [], $locale);
        }
        if (isset($names['gift'])) {
            $benefits[] = $this->trans('A gift: %product%', ['%product%' => $names['gift']], $locale);
        }

        $conditions = [];
        // First: what the percent or amount applies to, when it is not the whole order.
        switch (DiscountTarget::of($row)) {
            case DiscountTarget::ONE_PRODUCT:
                $conditions[] = isset($names['reduction']) && '' !== $names['reduction']
                    ? $this->trans('Only on %product%', ['%product%' => $names['reduction']], $locale)
                    : $this->trans('On some products only', [], $locale);
                break;
            case DiscountTarget::CHEAPEST_PRODUCT:
                $conditions[] = $this->trans('Only on the cheapest product of your cart', [], $locale);
                break;
            case DiscountTarget::SELECTED_PRODUCTS:
                // The product conditions of the rule say which ones: the line below, unless there are none.
                if (!$hasProductRestrictions) {
                    $conditions[] = $this->trans('On some products only', [], $locale);
                }
                break;
            case DiscountTarget::ORDER:
                break;
        }
        if ((float) $row['minimum_amount'] > 0) {
            $conditions[] = $this->trans('From %amount% of purchases', [
                '%amount%' => $this->price((float) $row['minimum_amount'], (int) $row['minimum_amount_currency'], $idLang),
            ], $locale);
        }
        if ($hasProductRestrictions) {
            $conditions[] = $this->trans('On some products only', [], $locale);
        }
        // NULL is unlimited (PrestaShop 9.1+): nothing to say.
        if (null !== $row['quantity_per_user'] && (int) $row['quantity_per_user'] > 1) {
            $conditions[] = $this->trans('Usable %count% times', ['%count%' => (int) $row['quantity_per_user']], $locale);
        }

        return [
            'code' => '' !== trim((string) $row['code']) ? (string) $row['code'] : null,
            'value' => implode(' + ', $benefits),
            'conditions' => implode(' · ', $conditions),
            // date_to NULL is a rule that never expires (PrestaShop 9.2+).
            'validity' => null === $row['date_to'] || '' === (string) $row['date_to']
                ? $this->trans('No end date', [], $locale)
                : $this->trans('Valid until %date%', ['%date%' => $this->date((string) $row['date_to'], $idLang)], $locale),
        ];
    }

    /**
     * Names of the products the cart rule puts in the e-mail, in the customer's language: the gift
     * product and the one product a percent or amount applies to. The sending checks them too, as
     * anyone allowed to edit products can rename them.
     *
     * @param array<string, mixed> $row cart_rule row
     *
     * @return array{gift?: string, reduction?: string}
     */
    public function productNames(array $row, int $idLang): array
    {
        $names = [];
        if ((int) $row['gift_product'] > 0) {
            $name = \Product::getProductName((int) $row['gift_product'], (int) $row['gift_product_attribute'], $idLang);
            $names['gift'] = is_string($name) ? $name : '';
        }
        if (DiscountTarget::ONE_PRODUCT === DiscountTarget::of($row)) {
            $name = \Product::getProductName((int) $row['reduction_product'], null, $idLang);
            $names['reduction'] = is_string($name) ? $name : '';
        }

        return $names;
    }

    /**
     * Label and address of the button, a page of this shop in the customer's language.
     *
     * @return array{label: string, url: string}
     */
    public function button(ButtonTarget $target, ?int $idProduct, int $idLang, int $idShop): array
    {
        \ShopUrl::cacheMainDomainForShop($idShop);
        $link = $this->link();
        $url = match ($target) {
            ButtonTarget::SHOP => $link->getPageLink('index', true, $idLang, null, false, $idShop),
            ButtonTarget::ACCOUNT_VOUCHERS => $link->getPageLink('discount', true, $idLang, null, false, $idShop),
            ButtonTarget::CONTACT => $link->getPageLink('contact', true, $idLang, null, false, $idShop),
            ButtonTarget::PRODUCT => $link->getProductLink((int) $idProduct, null, null, null, $idLang, $idShop),
        };

        return ['label' => $this->trans($target->label(), [], $this->locale($idLang)), 'url' => self::safeUrl((string) $url)];
    }

    /**
     * Unsubscribe link of a test e-mail: the same page, which says it is a test link and unsubscribes
     * nobody, so the employee can check it (or forward the test) safely.
     */
    public function testUnsubscribeUrl(int $idShop, int $idLang): string
    {
        \ShopUrl::cacheMainDomainForShop($idShop);

        return self::safeUrl($this->link()->getModuleLink(self::MODULE_NAME, 'unsubscribe', ['t' => self::TEST_UNSUBSCRIBE_TOKEN], true, $idLang, $idShop));
    }

    public function unsubscribeUrl(int $idCustomer, int $idShop, int $idLang): string
    {
        \ShopUrl::cacheMainDomainForShop($idShop);

        return self::safeUrl($this->link()->getModuleLink(
            self::MODULE_NAME,
            'unsubscribe',
            ['t' => UnsubscribeToken::forShop()->create($idCustomer, $idShop)],
            true,
            $idLang,
            $idShop
        ));
    }

    /**
     * Sender and reply address the e-mail will carry: the shop e-mail address (Mail::Send default),
     * replies to the first customer service contact that has an address.
     *
     * @return array{from: string, reply_to: ?array{email: string, name: string}}
     */
    public function sender(int $idShop, int $idLang): array
    {
        $from = sprintf(
            '%s <%s>',
            (string) \Configuration::get('PS_SHOP_NAME', null, null, $idShop),
            (string) \Configuration::get('PS_SHOP_EMAIL', null, null, $idShop)
        );
        foreach (\Contact::getContacts($idLang) as $contact) {
            if (!empty($contact['customer_service']) && \Validate::isEmail((string) ($contact['email'] ?? ''))) {
                return ['from' => $from, 'reply_to' => ['email' => (string) $contact['email'], 'name' => (string) ($contact['name'] ?? '')]];
            }
        }

        return ['from' => $from, 'reply_to' => null];
    }

    public function shopName(int $idShop): string
    {
        return (string) \Configuration::get('PS_SHOP_NAME', null, null, $idShop);
    }

    /**
     * @param array<string, string> $vars values already escaped for HTML
     * @param ?array{email: string, name: string} $replyTo
     */
    public function send(string $template, string $subject, array $vars, string $to, string $toName, int $idLang, int $idShop, ?array $replyTo): bool
    {
        \ShopUrl::cacheMainDomainForShop($idShop);

        return (bool) \Mail::Send(
            $idLang,
            $template,
            $subject,
            $vars,
            $to,
            $toName,
            null,
            null,
            null,
            null,
            _PS_MODULE_DIR_ . self::MODULE_NAME . '/mails/',
            // false: a mail failure is reported to the caller instead of ending the request.
            false,
            $idShop,
            null,
            $replyTo['email'] ?? null,
            $replyTo['name'] ?? null
        );
    }

    /**
     * A string of the shop side of the module in the customer's language.
     *
     * @param array<string, int|string> $parameters
     */
    public function translate(string $text, array $parameters, int $idLang): string
    {
        return $this->trans($text, $parameters, $this->locale($idLang));
    }

    /**
     * Links go into an href and the text version as they are: a character that could break out of
     * the attribute is refused rather than escaped (an escaped & would break the text version).
     */
    private static function safeUrl(string $url): string
    {
        if (1 === preg_match('/["<>\s]/', $url) || 1 !== preg_match('~^https?://~i', $url)) {
            throw new \UnexpectedValueException('The shop returned a link that cannot go into an e-mail.');
        }

        return $url;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function trans(string $text, array $parameters, string $locale): string
    {
        return \Context::getContext()->getTranslator()->trans($text, $parameters, self::TRANSLATION_DOMAIN, $locale);
    }

    private function locale(int $idLang): string
    {
        $language = new \Language($idLang);

        return \Validate::isLoadedObject($language) ? (string) $language->locale : 'en-US';
    }

    private function link(): \Link
    {
        $context = \Context::getContext();
        if (!$context->link instanceof \Link) {
            $context->link = new \Link();
        }

        return $context->link;
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private function price(float $amount, int $idCurrency, int $idLang): string
    {
        $currency = new \Currency($idCurrency > 0 ? $idCurrency : (int) \Configuration::get('PS_CURRENCY_DEFAULT'));
        $iso = \Validate::isLoadedObject($currency) ? (string) $currency->iso_code : 'EUR';
        try {
            // The customer's language, not the one of the employee or of the call.
            $context = \Context::getContext();
            $finder = new \PrestaShop\PrestaShop\Adapter\ContainerFinder($context);
            /** @var \PrestaShop\PrestaShop\Core\Localization\Locale\Repository $repository */
            $repository = $finder->getContainer()->get(\Tools::SERVICE_LOCALE_REPOSITORY);

            return (string) $repository->getLocale($this->locale($idLang))->formatPrice($amount, $iso);
        } catch (\Throwable $e) {
            \PrestaShopLogger::addLog('Minty MCP Server: price of a cart rule shown without the locale format: ' . $e->getMessage(), 2, null, 'Module', 0, true);

            return number_format($amount, 2, ',', ' ') . ' ' . $iso;
        }
    }

    private function date(string $date, int $idLang): string
    {
        $timestamp = strtotime($date);
        if (false === $timestamp) {
            return $date;
        }
        $language = new \Language($idLang);
        $format = \Validate::isLoadedObject($language) && '' !== (string) $language->date_format_lite ? (string) $language->date_format_lite : 'Y-m-d';

        return date($format, $timestamp);
    }
}
