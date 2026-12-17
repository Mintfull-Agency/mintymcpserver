<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

/**
 * JSON Schema fragments shared by the tool definitions.
 */
final class Schema
{
    /**
     * @return array<string, mixed>
     */
    public static function string(string $description): array
    {
        return ['type' => 'string', 'description' => $description];
    }

    /**
     * @return array<string, mixed>
     */
    public static function integer(string $description, ?int $minimum = null, ?int $maximum = null): array
    {
        $schema = ['type' => 'integer', 'description' => $description];
        if (null !== $minimum) {
            $schema['minimum'] = $minimum;
        }
        if (null !== $maximum) {
            $schema['maximum'] = $maximum;
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    public static function id(string $description): array
    {
        return self::integer($description, 1);
    }

    /**
     * @return array<string, mixed>
     */
    public static function number(string $description, ?float $minimum = null, ?float $maximum = null): array
    {
        $schema = ['type' => 'number', 'description' => $description];
        if (null !== $minimum) {
            $schema['minimum'] = $minimum;
        }
        if (null !== $maximum) {
            $schema['maximum'] = $maximum;
        }

        return $schema;
    }

    /**
     * @param bool|null $default value used when the argument is omitted, declared as the JSON Schema
     *                           "default" so clients and wrappers (ModuleGuard\GuardedToolProvider for
     *                           dry_run) read it from the schema
     *
     * @return array<string, mixed>
     */
    public static function boolean(string $description, ?bool $default = null): array
    {
        $schema = ['type' => 'boolean', 'description' => $description];
        if (null !== $default) {
            $schema['default'] = $default;
        }

        return $schema;
    }

    /**
     * @param list<string> $values
     *
     * @return array<string, mixed>
     */
    public static function enum(array $values, string $description): array
    {
        return ['type' => 'string', 'enum' => $values, 'description' => $description];
    }

    /**
     * @return array<string, mixed>
     */
    public static function idList(string $description): array
    {
        return ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'description' => $description];
    }

    /**
     * @return array<string, mixed>
     */
    public static function translatable(string $description): array
    {
        return [
            'description' => $description . ' A string, or an object keyed by language ISO code.',
            'anyOf' => [
                ['type' => 'string'],
                ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function date(string $description): array
    {
        return ['type' => 'string', 'format' => 'date', 'description' => $description . ' Format YYYY-MM-DD.'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function dateTime(string $description): array
    {
        return ['type' => 'string', 'description' => $description . ' Format YYYY-MM-DD or YYYY-MM-DD HH:MM:SS (shop time zone); ISO 8601 with an offset is converted to the shop time zone.'];
    }

    /**
     * @return array<string, mixed>
     */
    public static function language(): array
    {
        return self::string('Language ISO code for the returned texts (e.g. "fr"). Defaults to the shop default language.');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function pagination(int $defaultLimit = 20, int $maxLimit = 100): array
    {
        return [
            'limit' => self::integer(sprintf('Page size (1-%d, default %d).', $maxLimit, $defaultLimit), 1, $maxLimit),
            'offset' => self::integer('Number of results to skip.', 0),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function period(): array
    {
        return [
            'date_from' => self::date('First day of the period (inclusive). Defaults to 30 days ago.'),
            'date_to' => self::date('Last day of the period (inclusive). Defaults to today.'),
        ];
    }
}
