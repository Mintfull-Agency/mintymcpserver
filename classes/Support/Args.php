<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Typed and validated access to tool arguments. Lenient on representation
 * (numeric strings, "true"/"false"), strict on values.
 *
 * @api
 */
final class Args
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(private readonly array $values)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values) && null !== $this->values[$key];
    }

    public function raw(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function requireInt(string $key, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): int
    {
        $value = $this->int($key, null, $min, $max);
        if (null === $value) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" is required.', $key));
        }

        return $value;
    }

    public function int(string $key, ?int $default = null, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): ?int
    {
        if (!$this->has($key)) {
            return $default;
        }

        $value = $this->values[$key];
        if (is_string($value) && 1 === preg_match('/^-?\d+$/', trim($value))) {
            $value = (int) trim($value);
        } elseif (is_float($value) && is_finite($value) && floor($value) === $value) {
            $value = (int) $value;
        }

        if (!is_int($value)) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be an integer.', $key));
        }
        if ($value < $min || $value > $max) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be between %d and %d.', $key, $min, $max));
        }

        return $value;
    }

    public function float(string $key, ?float $default = null, ?float $min = null, ?float $max = null): ?float
    {
        if (!$this->has($key)) {
            return $default;
        }

        $value = $this->values[$key];
        if (is_string($value) && is_numeric(trim($value))) {
            $value = (float) trim($value);
        }
        if (is_int($value)) {
            $value = (float) $value;
        }
        if (!is_float($value) || !is_finite($value)) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be a number.', $key));
        }
        if ((null !== $min && $value < $min) || (null !== $max && $value > $max)) {
            throw new InvalidArgumentsException(sprintf(
                'Argument "%s" must be between %s and %s.',
                $key,
                null === $min ? '-inf' : (string) $min,
                null === $max ? '+inf' : (string) $max
            ));
        }

        return $value;
    }

    public function requireString(string $key, int $maxLength = 0): string
    {
        $value = $this->string($key, null, $maxLength);
        if (null === $value || '' === trim($value)) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" is required.', $key));
        }

        return $value;
    }

    public function string(string $key, ?string $default = null, int $maxLength = 0): ?string
    {
        if (!$this->has($key)) {
            return $default;
        }

        $value = $this->values[$key];
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be a string.', $key));
        }
        if ($maxLength > 0 && mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" cannot exceed %d characters.', $key, $maxLength));
        }

        return $value;
    }

    /**
     * Like string(), but trims the value first: the length limit applies to what is saved,
     * so a value padded with spaces is not refused for its padding.
     */
    public function trimmedString(string $key, ?string $default = null, int $maxLength = 0): ?string
    {
        if (!$this->has($key)) {
            return $default;
        }

        $value = trim((string) $this->string($key));
        if ($maxLength > 0 && mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" cannot exceed %d characters.', $key, $maxLength));
        }

        return $value;
    }

    public function bool(string $key, ?bool $default = null): ?bool
    {
        if (!$this->has($key)) {
            return $default;
        }

        $value = $this->values[$key];
        if (is_bool($value)) {
            return $value;
        }
        if (in_array($value, [1, '1', 'true', 'yes'], true)) {
            return true;
        }
        if (in_array($value, [0, '0', 'false', 'no'], true)) {
            return false;
        }

        throw new InvalidArgumentsException(sprintf('Argument "%s" must be a boolean.', $key));
    }

    /**
     * @param list<string> $allowed
     */
    public function enum(string $key, array $allowed, ?string $default = null): ?string
    {
        $value = $this->string($key, $default);
        if (null !== $value && !in_array($value, $allowed, true)) {
            throw new InvalidArgumentsException(sprintf(
                'Argument "%s" must be one of: %s.',
                $key,
                implode(', ', $allowed)
            ));
        }

        return $value;
    }

    /**
     * @param list<string> $allowed
     */
    public function requireEnum(string $key, array $allowed): string
    {
        $value = $this->enum($key, $allowed);
        if (null === $value) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" is required (one of: %s).', $key, implode(', ', $allowed)));
        }

        return $value;
    }

    /**
     * A calendar date, returned as Y-m-d.
     */
    public function date(string $key, ?string $default = null): ?string
    {
        $value = $this->string($key);
        if (null === $value) {
            return $default;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value));
        if (false === $date || $date->format('Y-m-d') !== trim($value)) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be a date formatted YYYY-MM-DD.', $key));
        }

        return $date->format('Y-m-d');
    }

    /**
     * A date or date-time (YYYY-MM-DD, YYYY-MM-DD HH:MM:SS or ISO 8601), returned as Y-m-d H:i:s in
     * the shop time zone: a value with an offset ("Z", "+02:00") is converted to it.
     */
    public function dateTime(string $key, bool $endOfDay = false): ?string
    {
        $value = $this->string($key);
        if (null === $value) {
            return null;
        }

        $value = trim($value);
        if (1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $value .= $endOfDay ? ' 23:59:59' : ' 00:00:00';
        }

        $formats = ['Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.uP', 'Y-m-d H:i'];
        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value);
            if (false !== $date) {
                // An impossible date (2026-02-30, 24:00:00) is rolled over by the parser with a warning:
                // refuse it. getLastErrors() is always an array on PHP 8.1, false without errors from 8.2.
                $errors = \DateTimeImmutable::getLastErrors();
                if (false !== $errors && $errors['warning_count'] > 0) {
                    throw new InvalidArgumentsException(sprintf('Argument "%s" is not a valid date.', $key));
                }
                // PrestaShop stores dates in the shop time zone, the PHP default one.
                return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
            }
        }

        throw new InvalidArgumentsException(sprintf('Argument "%s" must be a date (YYYY-MM-DD), a date-time (YYYY-MM-DD HH:MM:SS) or ISO 8601 with an offset.', $key));
    }

    /**
     * @return list<int>|null
     */
    public function intList(string $key, int $maxItems = 100): ?array
    {
        if (!$this->has($key)) {
            return null;
        }

        $value = $this->values[$key];
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" must be an array of integers.', $key));
        }
        if (count($value) > $maxItems) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" cannot contain more than %d items.', $key, $maxItems));
        }

        $result = [];
        foreach ($value as $item) {
            if (is_string($item) && ctype_digit($item)) {
                $item = (int) $item;
            }
            if (!is_int($item) || $item <= 0) {
                throw new InvalidArgumentsException(sprintf('Argument "%s" must only contain positive integers.', $key));
            }
            $result[] = $item;
        }

        return array_values(array_unique($result));
    }

    public function limit(int $default = 20, int $max = 100): int
    {
        return (int) $this->int('limit', $default, 1, $max);
    }

    public function offset(): int
    {
        return (int) $this->int('offset', 0, 0, 1000000);
    }
}
