<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Translation;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\History\OwnSettings;

/**
 * Translation instructions of a shop: style, glossary and terms never translated. They serve
 * every translation the agent makes (PrettyBlocks, products, categories, CMS pages), whether
 * PrettyBlocks is installed or not.
 *
 * Stored in Configuration, shop by shop. A shop without its own value inherits the one saved
 * for all shops. An empty string saved for a shop is an own value: it clears the text there
 * instead of inheriting it.
 */
class TranslationGuidelines
{
    public const STYLE = OwnSettings::TRANSLATION_STYLE;
    public const GLOSSARY = OwnSettings::TRANSLATION_GLOSSARY;
    public const KEEP = OwnSettings::TRANSLATION_KEEP;

    /** Maximum length of each text, after cleaning. */
    public const MAX_LENGTH = 8000;

    /** Value of $idShop that targets the value saved for all shops. */
    public const ALL_SHOPS = 0;

    /**
     * Field name => configuration key.
     */
    public const FIELDS = [
        'style' => self::STYLE,
        'glossary' => self::GLOSSARY,
        'do_not_translate' => self::KEEP,
    ];

    /**
     * English labels, used in prompts and as back-office field labels.
     */
    public const LABELS = [
        'style' => 'Style',
        'glossary' => 'Glossary',
        'do_not_translate' => 'Never translate',
    ];

    /**
     * English help texts of the back-office fields.
     */
    public const HELP = [
        'style' => 'Tone of the brand, audience, target market, spelling variant (e.g. British English).',
        'glossary' => 'Imposed translations, one per line.',
        'do_not_translate' => 'Brand, range and product names kept as they are, one per line.',
    ];

    public const EMPTY_PROMPT_TEXT = 'None written yet: ask me about the tone and the terms to keep if in doubt.';

    /**
     * Guidelines in force on a shop: its own values, or the all-shops ones where it has none.
     *
     * @return array{style: string, glossary: string, do_not_translate: string}
     */
    public function get(int $idShop): array
    {
        $guidelines = ['style' => '', 'glossary' => '', 'do_not_translate' => ''];
        foreach (self::FIELDS as $field => $key) {
            $guidelines[$field] = self::ALL_SHOPS === $idShop
                ? (string) \Configuration::getGlobalValue($key)
                : (string) \Configuration::get($key, null, null, $idShop, '');
        }

        return $guidelines;
    }

    /**
     * Values saved for all shops.
     *
     * @return array{style: string, glossary: string, do_not_translate: string}
     */
    public function getAllShops(): array
    {
        return $this->get(self::ALL_SHOPS);
    }

    /**
     * Own values of a shop, null for a field it inherits from all shops.
     *
     * @return array{style: ?string, glossary: ?string, do_not_translate: ?string}
     */
    public function getOwn(int $idShop): array
    {
        $effective = $this->get($idShop);
        $own = ['style' => null, 'glossary' => null, 'do_not_translate' => null];
        foreach (array_keys(self::FIELDS) as $field) {
            if ($this->hasOwnValue($idShop, $field)) {
                $own[$field] = $effective[$field];
            }
        }

        return $own;
    }

    /**
     * Whether the shop stores its own value for a field (false: it inherits the all-shops value).
     */
    public function hasOwnValue(int $idShop, string $field): bool
    {
        if (self::ALL_SHOPS === $idShop || !\Shop::isFeatureActive()) {
            return false;
        }

        return \Configuration::getIdByNameFromGivenContext(self::key($field), null, $idShop) > 0;
    }

    public function isEmpty(int $idShop): bool
    {
        return '' === implode('', $this->get($idShop));
    }

    /**
     * Replaces some texts. A missing or null field is kept, "" clears it.
     * $idShop = ALL_SHOPS writes the value every shop without its own inherits.
     *
     * @param array<string, string|null> $partial field name => new text
     *
     * @throws InvalidArgumentsException when a field is unknown or a text is too long; nothing is written then
     */
    public function set(int $idShop, array $partial): void
    {
        foreach (self::normalise($partial) as $field => $value) {
            $key = self::FIELDS[$field];
            // Reported by hand: PrestaShop before 9.1.0 runs no hook on configuration writes.
            if (self::ALL_SHOPS === $idShop) {
                ChangeCapture::active()?->configurationWillChange($key, false, 0, 0);
            } else {
                ChangeCapture::active()?->configurationWillChange($key, false, null, $idShop);
            }
            $saved = self::ALL_SHOPS === $idShop
                ? \Configuration::updateGlobalValue($key, $value)
                : \Configuration::updateValue($key, $value, false, null, $idShop);
            if (!$saved) {
                throw new \RuntimeException(sprintf('The translation guideline "%s" could not be saved for shop %d.', $field, $idShop));
            }
        }
    }

    /**
     * Drops the own values of a shop, so it inherits the all-shops ones again.
     *
     * @param list<string>|null $fields null for every field
     */
    public function inherit(int $idShop, ?array $fields = null): void
    {
        if (self::ALL_SHOPS === $idShop) {
            return;
        }
        foreach ($fields ?? array_keys(self::FIELDS) as $field) {
            \Configuration::deleteFromGivenContext(self::key($field), null, $idShop);
        }
    }

    /**
     * Configuration keys to delete on uninstall.
     *
     * @return list<string>
     */
    public static function configurationKeys(): array
    {
        return array_values(self::FIELDS);
    }

    /**
     * Cleaned texts of a partial update, by field name; missing and null fields are left out.
     *
     * @param array<string, mixed> $partial
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentsException
     */
    public static function normalise(array $partial): array
    {
        $unknown = array_diff(array_map('strval', array_keys($partial)), array_keys(self::FIELDS));
        if ([] !== $unknown) {
            throw new InvalidArgumentsException(
                sprintf('Unknown translation guideline field(s): %s.', implode(', ', $unknown)),
                sprintf('Use only: %s.', implode(', ', array_keys(self::FIELDS)))
            );
        }

        $clean = [];
        foreach (array_keys(self::FIELDS) as $field) {
            if (!isset($partial[$field])) {
                continue;
            }
            if (!is_string($partial[$field])) {
                throw new InvalidArgumentsException(sprintf('"%s" must be a text.', $field));
            }
            $clean[$field] = self::clean($partial[$field]);
            if (mb_strlen($clean[$field]) > self::MAX_LENGTH) {
                throw new InvalidArgumentsException(
                    sprintf('"%s" is limited to %d characters.', $field, self::MAX_LENGTH),
                    'Shorten it, then send it again. Nothing was saved.',
                    [$field => sprintf('Longer than %d characters.', self::MAX_LENGTH)]
                );
            }
        }

        return $clean;
    }

    public static function clean(string $text): string
    {
        return trim(strip_tags($text));
    }

    /**
     * The guidelines as a plain-text block for a prompt or an agent instruction.
     *
     * @param array{style: string, glossary: string, do_not_translate: string} $guidelines
     * @param string $whenEmpty text returned when nothing is written
     */
    public static function toPromptText(array $guidelines, string $whenEmpty = self::EMPTY_PROMPT_TEXT): string
    {
        $lines = [];
        foreach (self::LABELS as $field => $label) {
            if ('' !== ($guidelines[$field] ?? '')) {
                $lines[] = $label . ":\n" . $guidelines[$field];
            }
        }

        return [] === $lines ? $whenEmpty : implode("\n\n", $lines);
    }

    private static function key(string $field): string
    {
        if (!isset(self::FIELDS[$field])) {
            throw new \InvalidArgumentException(sprintf('Unknown translation guideline field "%s".', $field));
        }

        return self::FIELDS[$field];
    }
}
