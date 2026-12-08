<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Runs PrestaShop's own ObjectModel validation (the rules of the back office) on every field and
 * turns each failure into an explicit message named after the tool argument, with the language.
 */
final class ObjectValidator
{
    /**
     * What each PrestaShop validation rule expects, in words a user can act on.
     */
    private const RULE_HINTS = [
        'isCatalogName' => 'must not contain the characters < > ; = # { }',
        'isGenericName' => 'must not contain the characters < > = { }',
        'isReference' => 'must not contain the characters < > ; = # { }',
        'isName' => 'may only contain letters, spaces, apostrophes, dots and hyphens',
        'isCustomerName' => 'may only contain letters, spaces, apostrophes, dots and hyphens',
        'isCleanHtml' => 'contains HTML that PrestaShop refuses (scripts, iframes or on... event attributes)',
        'isLinkRewrite' => 'may only contain lowercase letters, digits, hyphens and underscores',
        'isEan13' => 'must be an EAN-13 barcode (up to 13 digits)',
        'isGtin' => 'must be a GTIN barcode (EAN-13 or GTIN-14, up to 14 digits)',
        'isUpc' => 'must be a UPC barcode (up to 12 digits)',
        'isIsbn' => 'must be an ISBN-10 or ISBN-13 (digits, with or without hyphens)',
        'isMpn' => 'must be a manufacturer part number of 40 characters at most',
        'isPrice' => 'must be a positive amount',
        'isNegativePrice' => 'must be an amount',
        'isEmail' => 'must be a valid email address',
        'isPhoneNumber' => 'may only contain digits, spaces and the characters + ( ) . -',
        'isPostCode' => 'must be a valid postcode',
        'isCityName' => 'must not contain the characters ! < > ; ? = + @ # " ° { } _ $ %',
        'isAddress' => 'must not contain the characters ! < > ? = + @ { } _ $ %',
        'isBirthDate' => 'must be a past date formatted YYYY-MM-DD',
        'isDate' => 'must be a date formatted YYYY-MM-DD',
        'isDateFormat' => 'must be a date formatted YYYY-MM-DD or YYYY-MM-DD HH:MM:SS',
        'isUnsignedId' => 'must be a positive id',
        'isUnsignedInt' => 'must be a positive integer',
        'isInt' => 'must be an integer',
        'isUnsignedFloat' => 'must be a positive number',
        'isFloat' => 'must be a number',
        'isBool' => 'must be true or false',
        'isMessage' => 'must not contain the characters < > { }',
        'isDniLite' => 'must be a valid identification number',
        'isSiret' => 'must be a valid SIRET (14 digits)',
        'isApe' => 'must be a valid APE code',
        'isUrl' => 'must be a valid URL',
        'isAbsoluteUrl' => 'must be a full URL starting with http:// or https://',
        'isDiscountName' => 'must not contain the characters < > = { }',
    ];

    /**
     * Rules of PrestaShop 9.2.1+ that read the object (cart rule name): a value is only required
     * while the object is enabled. Called with the object by the core only. They replaced
     * isCleanHtml on an HTML field: that check is kept here, the name is shown to customers.
     */
    private const WHEN_ACTIVE_RULES = ['isRequiredWhenActive', 'defaultLanguageRequiredWhenActive'];

    /**
     * @param array<string, string> $argumentNames ObjectModel property => tool argument name
     * @param array<string, true|array<int, true>>|null $only for a partial update, the fields written
     *                                                      (ObjectModel::setFieldsToUpdate() format); null checks every field
     *
     * @throws InvalidArgumentsException listing every invalid field
     */
    public static function assertValid(\ObjectModel $object, array $argumentNames = [], ?string $hint = null, ?array $only = null): void
    {
        $errors = self::errors($object, $argumentNames, $only);
        if ([] === $errors) {
            return;
        }

        $lines = [];
        foreach ($errors as $field => $problem) {
            $lines[] = sprintf('%s %s', $field, $problem);
        }

        throw new InvalidArgumentsException(
            'Some values were refused by PrestaShop: ' . implode('; ', $lines) . '.',
            $hint ?? 'Correct these values and call the tool again. Nothing was saved.',
            $errors
        );
    }

    /**
     * @param array<string, string> $argumentNames
     * @param array<string, true|array<int, true>>|null $only
     *
     * @return array<string, string> "argument (lang)" => problem
     */
    public static function errors(\ObjectModel $object, array $argumentNames = [], ?array $only = null): array
    {
        $definition = \ObjectModel::getDefinition($object);
        $defaultIdLang = (int) \Configuration::get('PS_LANG_DEFAULT');
        $errors = [];

        foreach ($definition['fields'] as $property => $rules) {
            // As ObjectModel::validateFields() on a partial update: the lang and shop fields not
            // written are skipped, every common field is still checked.
            if (null !== $only && !isset($only[$property]) && (!empty($rules['lang']) || !empty($rules['shop']))) {
                continue;
            }
            $name = $argumentNames[$property] ?? $property;

            if (!empty($rules['lang'])) {
                $values = is_array($object->{$property} ?? null) ? $object->{$property} : [];
                if (null !== $only && is_array($only[$property])) {
                    // Like the core's partial update: the languages not written are not checked.
                    $values = array_intersect_key($values, $only[$property]);
                }
                if ((null === $only || !is_array($only[$property]) || isset($only[$property][$defaultIdLang]))
                    && (!empty($rules['required']) || self::requiredWhileActive($rules, $object)) && self::isEmpty($values[$defaultIdLang] ?? null)) {
                    $errors[sprintf('%s (%s)', $name, \Language::getIsoById($defaultIdLang))] = 'is required';
                }
                foreach ($values as $idLang => $value) {
                    if (self::isEmpty($value)) {
                        continue;
                    }
                    $problem = self::problem($rules, $value);
                    if (null !== $problem) {
                        $errors[sprintf('%s (%s)', $name, \Language::getIsoById((int) $idLang))] = $problem;
                    }
                }
                continue;
            }

            $value = $object->{$property} ?? null;
            if (self::isEmpty($value)) {
                if (!empty($rules['required']) || self::requiredWhileActive($rules, $object)) {
                    $errors[$name] = 'is required';
                }
                continue;
            }
            $problem = self::problem($rules, $value);
            if (null !== $problem) {
                $errors[$name] = $problem;
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $rules
     */
    private static function problem(array $rules, mixed $value): ?string
    {
        if (isset($rules['size']) && is_string($value)) {
            $max = is_array($rules['size']) ? (int) ($rules['size']['max'] ?? 0) : (int) $rules['size'];
            if ($max > 0 && mb_strlen($value) > $max) {
                return sprintf('is too long (%d characters maximum, %d given)', $max, mb_strlen($value));
            }
        }

        $rule = $rules['validate'] ?? null;
        if (in_array($rule, self::WHEN_ACTIVE_RULES, true)) {
            $rule = \ObjectModel::TYPE_HTML === ($rules['type'] ?? null) ? 'isCleanHtml' : null;
        }
        if (!is_string($rule) || !method_exists('Validate', $rule)) {
            return null;
        }

        $valid = 'isCleanHtml' === $rule
            ? \Validate::isCleanHtml((string) $value, (bool) \Configuration::get('PS_ALLOW_HTML_IFRAME'))
            : \Validate::$rule($value);

        return $valid ? null : (self::RULE_HINTS[$rule] ?? sprintf('is not valid (PrestaShop rule %s)', $rule));
    }

    /**
     * @param array<string, mixed> $rules
     */
    private static function requiredWhileActive(array $rules, \ObjectModel $object): bool
    {
        return in_array($rules['validate'] ?? null, self::WHEN_ACTIVE_RULES, true)
            && (!property_exists($object, 'active') || (bool) $object->active);
    }

    private static function isEmpty(mixed $value): bool
    {
        return null === $value || '' === $value || (is_array($value) && [] === $value);
    }
}
