<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Bridges language ISO codes (what the AI uses) and PrestaShop language ids.
 */
class LanguageResolver
{
    /** @var array<int, list<array{id_lang: int, iso_code: string, name: string}>> */
    private array $cache = [];

    /**
     * @return list<array{id_lang: int, iso_code: string, name: string}>
     */
    public function languages(int $idShop): array
    {
        if (!isset($this->cache[$idShop])) {
            $this->cache[$idShop] = array_values(array_map(
                static fn (array $language): array => [
                    'id_lang' => (int) $language['id_lang'],
                    'iso_code' => (string) $language['iso_code'],
                    'name' => (string) $language['name'],
                ],
                \Language::getLanguages(true, $idShop)
            ));
        }

        return $this->cache[$idShop];
    }

    /**
     * @return list<int>
     */
    public function languageIds(int $idShop): array
    {
        return array_map(static fn (array $language): int => $language['id_lang'], $this->languages($idShop));
    }

    public function isoCode(int $idLang, int $idShop): string
    {
        foreach ($this->languages($idShop) as $language) {
            if ($language['id_lang'] === $idLang) {
                return $language['iso_code'];
            }
        }

        return (string) \Language::getIsoById($idLang);
    }

    public function resolveIdLang(?string $isoCode, int $idShop, int $defaultIdLang): int
    {
        if (null === $isoCode || '' === $isoCode) {
            return $defaultIdLang;
        }

        foreach ($this->languages($idShop) as $language) {
            if (0 === strcasecmp($language['iso_code'], $isoCode)) {
                return $language['id_lang'];
            }
        }

        throw new InvalidArgumentsException(sprintf(
            'Unknown or inactive language "%s". Available: %s.',
            $isoCode,
            implode(', ', array_map(static fn (array $language): string => $language['iso_code'], $this->languages($idShop)))
        ));
    }

    /**
     * Converts a multilingual argument to PrestaShop's [id_lang => value] format.
     *
     * A plain string fills every language when $stringFillsAllLanguages is true,
     * otherwise only the default language. An object is keyed by ISO code.
     *
     * @return array<int, string>
     */
    public function toLangValues(
        mixed $value,
        string $field,
        int $idShop,
        int $defaultIdLang,
        bool $stringFillsAllLanguages,
        int $maxLength = 0,
    ): array {
        if (is_string($value)) {
            $this->assertLength($value, $field, $maxLength);
            $ids = $stringFillsAllLanguages ? $this->languageIds($idShop) : [$defaultIdLang];

            return array_fill_keys($ids, $value);
        }

        if (!is_array($value) || [] === $value || array_is_list($value)) {
            throw new InvalidArgumentsException(sprintf(
                'Argument "%s" must be a string or an object keyed by language ISO code, e.g. {"fr": "...", "en": "..."}.',
                $field
            ));
        }

        $result = [];
        foreach ($value as $isoCode => $translation) {
            if (!is_string($translation)) {
                throw new InvalidArgumentsException(sprintf('Argument "%s.%s" must be a string.', $field, (string) $isoCode));
            }
            $this->assertLength($translation, $field . '.' . $isoCode, $maxLength);
            $result[$this->resolveIdLang((string) $isoCode, $idShop, $defaultIdLang)] = $translation;
        }

        return $result;
    }

    private function assertLength(string $value, string $field, int $maxLength): void
    {
        if ($maxLength > 0 && mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" cannot exceed %d characters.', $field, $maxLength));
        }
    }
}
