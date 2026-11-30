<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * A configuration value at one level (shop group, shop): absent, a single value, or one value per language.
 */
final class ConfigurationValue
{
    /**
     * @param array<int, string|null>|string|null $value a map id_lang => value when multilingual
     */
    public function __construct(
        public readonly bool $exists,
        public readonly array|string|null $value,
    ) {
    }

    public static function absent(): self
    {
        return new self(false, null);
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * @return array{exists: bool, value: array<int, string|null>|string|null}
     */
    public function toArray(): array
    {
        $value = $this->value;
        if (is_array($value)) {
            ksort($value);
        }

        return ['exists' => $this->exists, 'value' => $this->exists ? $value : null];
    }

    /**
     * @param mixed $data as stored by toArray()
     */
    public static function fromArray(mixed $data): self
    {
        if (!is_array($data) || empty($data['exists'])) {
            return self::absent();
        }
        $value = $data['value'] ?? null;
        if (is_array($value)) {
            $values = [];
            foreach ($value as $idLang => $text) {
                $values[(int) $idLang] = null === $text ? null : (string) $text;
            }

            return new self(true, $values);
        }

        return new self(true, null === $value ? null : (string) $value);
    }
}
