<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\LanguageResolver;
use Mintfull\MintyMcpServer\Support\ScriptUrl;

/**
 * Texts by language from tool arguments: a plain string, or an object keyed by language ISO code.
 * Plain texts are checked afterwards by the ObjectModel rules (ObjectValidator); HTML is cleaned here.
 */
class TextInput
{
    public function __construct(private readonly LanguageResolver $languages)
    {
    }

    public function languages(): LanguageResolver
    {
        return $this->languages;
    }

    /**
     * Language of a read or of a plain-string update: the "language" argument, or the shop default.
     */
    public function idLang(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language'), $ctx->idShop, $ctx->idLang);
    }

    public function isoCode(int $idLang, AuthContext $ctx): string
    {
        return $this->languages->isoCode($idLang, $ctx->idShop);
    }

    /**
     * Values of a translatable argument for a creation: a plain string goes to every language,
     * and the languages an object leaves out get the text of the default language (or the first given).
     *
     * @return array<int, string>|null null when the argument is absent
     */
    public function forCreation(Args $args, string $key, AuthContext $ctx, int $maxLength = 0): ?array
    {
        if (!$args->has($key)) {
            return null;
        }
        $values = $this->languages->toLangValues($args->raw($key), $key, $ctx->idShop, $ctx->idLang, true, $maxLength);

        return self::fillMissing($values, $this->languages->languageIds($ctx->idShop), $ctx->idLang);
    }

    /**
     * Values of a translatable argument for an update: a plain string changes the language
     * given in "language" (or the shop default), an object the languages it names.
     *
     * @return array<int, string>|null null when the argument is absent
     */
    public function forUpdate(Args $args, string $key, AuthContext $ctx, int $idLang, int $maxLength = 0): ?array
    {
        if (!$args->has($key)) {
            return null;
        }

        return $this->languages->toLangValues($args->raw($key), $key, $ctx->idShop, $idLang, false, $maxLength);
    }

    /**
     * @param array<int, string> $values
     * @param list<int> $languageIds
     *
     * @return array<int, string>
     */
    public static function fillMissing(array $values, array $languageIds, int $defaultIdLang): array
    {
        if ([] === $values) {
            return $values;
        }
        $fallback = $values[$defaultIdLang] ?? (string) reset($values);
        foreach ($languageIds as $idLang) {
            if (!isset($values[$idLang]) || '' === trim($values[$idLang])) {
                $values[$idLang] = $fallback;
            }
        }

        return $values;
    }

    /**
     * Cleans HTML the way the back office editor does, and refuses what stays unsafe.
     *
     * @param array<int, string> $values
     *
     * @return array<int, string>
     */
    public function html(array $values, string $field, int $idShop): array
    {
        foreach ($values as $idLang => $value) {
            $clean = '' === trim($value) ? '' : (string) \Tools::purifyHTML($value);
            if (!\Validate::isCleanHtml($clean, (bool) \Configuration::get('PS_ALLOW_HTML_IFRAME', null, null, $idShop))
                || ScriptUrl::htmlHasScriptUrl($clean)
            ) {
                $name = sprintf('%s (%s)', $field, $this->languages->isoCode((int) $idLang, $idShop));
                throw new InvalidArgumentsException(
                    sprintf('%s: no <script>, <iframe>, <embed>, on...= attributes or javascript: links.', $name),
                    'Remove the scripts, embeds and event attributes from the HTML (iframes are allowed only when the shop allows them). Nothing was saved.',
                    [$name => 'unsafe HTML']
                );
            }
            $values[$idLang] = $clean;
        }

        return $values;
    }

    /**
     * Refuses tags in a plain-text value (PrestaShop would store them as text, or refuse them).
     *
     * @param array<int, string> $values
     */
    public function assertPlain(array $values, string $field, int $idShop): void
    {
        foreach ($values as $idLang => $value) {
            if ($value !== strip_tags($value)) {
                $name = sprintf('%s (%s)', $field, $this->languages->isoCode((int) $idLang, $idShop));
                throw new InvalidArgumentsException(
                    sprintf('%s is plain text: HTML tags are not allowed.', $name),
                    'Send the text without tags. Nothing was saved.',
                    [$name => 'HTML tags']
                );
            }
        }
    }
}
