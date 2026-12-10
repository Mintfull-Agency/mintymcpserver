<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Checks an argument against the JSON Schema keywords its tool declares (enum, pattern, bounds,
 * lengths, items...), as the MCP SDK does before it calls a tool: a tool written for the SDK
 * may rely on them, for instance to put an "ASC" / "DESC" argument straight into SQL.
 *
 * The value has already been converted to the PHP type by AttributeToolAdapter, leniently ("2"
 * for an int). Its JSON type is still checked here: a PHP array holds a JSON array as well as a
 * JSON object, and an object sent for a list would skip "items".
 *
 * @internal
 */
final class SchemaConstraints
{
    /**
     * @param array<mixed>|\stdClass $schema
     *
     * @throws InvalidArgumentsException when the value breaks a constraint
     * @throws \UnexpectedValueException when the schema itself is unusable (invalid pattern)
     */
    public static function check(string $argument, array|\stdClass $schema, mixed $value): void
    {
        // null is left to the conversion: an optional nullable parameter is published without the null type.
        self::checkValue($argument, $argument, (array) $schema, self::jsonValue($value), null !== $value);
    }

    /**
     * @param array<mixed> $schema
     */
    private static function checkValue(string $argument, string $path, array $schema, mixed $value, bool $checkType): void
    {
        if ($checkType && isset($schema['type']) && !self::hasType($value, $schema['type'])) {
            $types = is_array($schema['type']) ? implode(' or ', array_filter($schema['type'], 'is_string')) : (string) (is_string($schema['type']) ? $schema['type'] : '');
            self::fail($argument, sprintf('Argument "%s" must be of type %s.', $path, $types));
        }
        if (null === $value) {
            return;
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && !self::inList($value, $schema['enum'])) {
            self::fail($argument, sprintf('Argument "%s" must be one of: %s.', $path, implode(', ', array_map(self::display(...), $schema['enum']))));
        }
        if (array_key_exists('const', $schema) && !self::inList($value, [$schema['const']])) {
            self::fail($argument, sprintf('Argument "%s" must be %s.', $path, self::display($schema['const'])));
        }

        if (is_string($value)) {
            self::checkString($argument, $path, $schema, $value);
        } elseif (is_int($value) || is_float($value)) {
            self::checkNumber($argument, $path, $schema, $value);
        } elseif (is_array($value) && array_is_list($value) && !self::isObjectSchema($schema)) {
            self::checkList($argument, $path, $schema, $value);
        } elseif (is_array($value)) {
            self::checkObject($argument, $path, $schema, $value);
        }
    }

    /**
     * @param array<mixed> $schema
     */
    private static function checkString(string $argument, string $path, array $schema, string $value): void
    {
        $length = mb_strlen($value);
        if (is_int($schema['minLength'] ?? null) && $length < $schema['minLength']) {
            self::fail($argument, sprintf('Argument "%s" must be at least %d characters long.', $path, $schema['minLength']));
        }
        if (is_int($schema['maxLength'] ?? null) && $length > $schema['maxLength']) {
            self::fail($argument, sprintf('Argument "%s" must be at most %d characters long.', $path, $schema['maxLength']));
        }
        if (is_string($schema['pattern'] ?? null) && !self::matches($schema['pattern'], $value)) {
            self::fail($argument, sprintf('Argument "%s" does not match the expected format.', $path));
        }
    }

    /**
     * @param array<mixed> $schema
     */
    private static function checkNumber(string $argument, string $path, array $schema, int|float $value): void
    {
        $bound = static fn (string $keyword): int|float|null => is_int($schema[$keyword] ?? null) || is_float($schema[$keyword] ?? null) ? $schema[$keyword] : null;

        if (null !== ($minimum = $bound('minimum')) && $value < $minimum) {
            self::fail($argument, sprintf('Argument "%s" must be greater than or equal to %s.', $path, $minimum));
        }
        if (null !== ($maximum = $bound('maximum')) && $value > $maximum) {
            self::fail($argument, sprintf('Argument "%s" must be less than or equal to %s.', $path, $maximum));
        }
        if (null !== ($minimum = $bound('exclusiveMinimum')) && $value <= $minimum) {
            self::fail($argument, sprintf('Argument "%s" must be greater than %s.', $path, $minimum));
        }
        if (null !== ($maximum = $bound('exclusiveMaximum')) && $value >= $maximum) {
            self::fail($argument, sprintf('Argument "%s" must be less than %s.', $path, $maximum));
        }
        $multipleOf = $bound('multipleOf');
        if (null !== $multipleOf && $multipleOf > 0) {
            $quotient = $value / $multipleOf;
            if (abs($quotient - round($quotient)) > 1e-9) {
                self::fail($argument, sprintf('Argument "%s" must be a multiple of %s.', $path, $multipleOf));
            }
        }
    }

    /**
     * @param array<mixed> $schema
     * @param list<mixed> $value
     */
    private static function checkList(string $argument, string $path, array $schema, array $value): void
    {
        $count = count($value);
        if (is_int($schema['minItems'] ?? null) && $count < $schema['minItems']) {
            self::fail($argument, sprintf('Argument "%s" must hold at least %d items.', $path, $schema['minItems']));
        }
        if (is_int($schema['maxItems'] ?? null) && $count > $schema['maxItems']) {
            self::fail($argument, sprintf('Argument "%s" must hold at most %d items.', $path, $schema['maxItems']));
        }
        if (true === ($schema['uniqueItems'] ?? null)) {
            $seen = [];
            foreach ($value as $item) {
                $key = serialize($item);
                if (isset($seen[$key])) {
                    self::fail($argument, sprintf('Argument "%s" must not hold the same item twice.', $path));
                }
                $seen[$key] = true;
            }
        }
        $items = $schema['items'] ?? null;
        if (is_array($items) || $items instanceof \stdClass) {
            foreach ($value as $index => $item) {
                self::checkValue($argument, sprintf('%s[%d]', $path, $index), (array) $items, $item, true);
            }
        }
    }

    /**
     * @param array<mixed> $schema
     * @param array<mixed> $value
     */
    private static function checkObject(string $argument, string $path, array $schema, array $value): void
    {
        $required = $schema['required'] ?? [];
        foreach (is_array($required) ? $required : [] as $name) {
            if (is_string($name) && !array_key_exists($name, $value)) {
                self::fail($argument, sprintf('Argument "%s.%s" is required.', $path, $name));
            }
        }
        $properties = $schema['properties'] ?? null;
        $declared = is_array($properties) || $properties instanceof \stdClass ? (array) $properties : [];
        // ps_mcp_tools uses it as the allow-list of the fields its write tools send to the webservice.
        $additional = $schema['additionalProperties'] ?? null;
        $extra = array_values(array_diff(array_map('strval', array_keys($value)), array_map('strval', array_keys($declared))));
        if (false === $additional && [] !== $extra) {
            self::fail($argument, sprintf('Argument "%s" does not accept: %s.', $path, implode(', ', $extra)));
        }
        if (is_array($additional) || $additional instanceof \stdClass) {
            foreach ($extra as $name) {
                self::checkValue($argument, $path . '.' . $name, (array) $additional, $value[$name], true);
            }
        }
        if ([] === $declared) {
            return;
        }
        foreach ($declared as $name => $propertySchema) {
            if (array_key_exists($name, $value) && (is_array($propertySchema) || $propertySchema instanceof \stdClass)) {
                self::checkValue($argument, $path . '.' . $name, (array) $propertySchema, $value[$name], true);
            }
        }
    }

    private static function matches(string $pattern, string $value): bool
    {
        // As opis/json-schema, the SDK's validator: a delimiter no pattern holds, so nothing to escape,
        // and D so that "$" does not accept a final line break.
        $regex = "\x07" . $pattern . "\x07uD";
        set_error_handler(static fn (): bool => true);
        try {
            $result = preg_match($regex, $value);
        } finally {
            restore_error_handler();
        }
        if (false === $result) {
            throw new \UnexpectedValueException(sprintf('The schema pattern "%s" is not a valid regular expression.', $pattern));
        }

        return 1 === $result;
    }

    private static function hasType(mixed $value, mixed $type): bool
    {
        foreach (is_array($type) ? $type : [$type] as $single) {
            $matches = match ($single) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && ([] === $value || !array_is_list($value)),
                'null' => null === $value,
                // An unknown type is the tool's business, not the client's.
                default => true,
            };
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $schema
     */
    private static function isObjectSchema(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        return 'object' === $type || (is_array($type) && in_array('object', $type, true) && !in_array('array', $type, true));
    }

    /**
     * @param array<mixed> $allowed
     */
    private static function inList(mixed $value, array $allowed): bool
    {
        foreach ($allowed as $candidate) {
            $candidate = self::jsonValue($candidate);
            $numbers = (is_int($value) || is_float($value)) && (is_int($candidate) || is_float($candidate));
            if ($numbers ? $value == $candidate : $value === $candidate) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value as JSON sees it: a backed enum case is its value, an object is an associative array.
     */
    private static function jsonValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if (is_array($value)) {
            return array_map(self::jsonValue(...), $value);
        }

        return $value;
    }

    private static function display(mixed $value): string
    {
        $value = self::jsonValue($value);

        if (null === $value) {
            return 'null';
        }

        return is_scalar($value) ? var_export($value, true) : (string) json_encode($value);
    }

    private static function fail(string $argument, string $message): never
    {
        throw new InvalidArgumentsException($message, null, [$argument => 'invalid value']);
    }
}
