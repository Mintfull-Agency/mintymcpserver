<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Compact;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;

/**
 * The arguments of one shop_run_write_batch call: a write tool, its items and the dry_run switch.
 *
 * McpServer runs each item through the same path as shop_run_write_tool (rights, rate limit,
 * audit); this class only reads the request, checks the arguments of an item that cannot be run
 * as a dry run, and shapes the answer.
 */
final class WriteBatch
{
    /** Most items of one call: enough for a page of products, small enough to review in one preview. */
    public const MAX_ITEMS = 30;

    public const MODE_DRY_RUN = 'dry_run';
    public const MODE_CHECK_ONLY = 'checked_only';
    public const MODE_RUN = 'run';

    /**
     * @param list<array<string, mixed>> $items
     */
    private function __construct(
        public readonly string $tool,
        public readonly array $items,
        public readonly bool $dryRun,
    ) {
    }

    /**
     * @param array<mixed> $arguments arguments of the batch call, already checked against its schema (names)
     *
     * @return self|string the request, or why it is refused (nothing runs)
     */
    public static function parse(array $arguments): self|string
    {
        $name = $arguments['name'] ?? null;
        if (!is_string($name) || '' === $name) {
            return sprintf('Argument "name" is required: the exact name of a write tool returned by %s.', CompactToolList::SEARCH_TOOL);
        }

        $items = $arguments['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || [] === $items) {
            return sprintf('Argument "items" is required: a list of 1 to %d objects, the arguments of each run of the tool.', self::MAX_ITEMS);
        }
        if (count($items) > self::MAX_ITEMS) {
            return sprintf('Too many items: %d given, %d at most per call. Split them over several calls.', count($items), self::MAX_ITEMS);
        }
        $parsed = [];
        foreach ($items as $index => $item) {
            if (!is_array($item) || ([] !== $item && array_is_list($item))) {
                return sprintf('Item %d must be an object: the arguments of the tool.', $index + 1);
            }
            /** @var array<string, mixed> $item */
            $parsed[] = $item;
        }

        $dryRun = $arguments['dry_run'] ?? true;
        if (!is_bool($dryRun)) {
            return 'Argument "dry_run" must be true or false.';
        }

        return new self($name, $parsed, $dryRun);
    }

    public static function offersDryRun(ToolDefinition $tool): bool
    {
        return array_key_exists('dry_run', $tool->properties);
    }

    /**
     * The 1-based position of the first item that sets dry_run itself, when the tool offers it:
     * the batch decides it for every item, so that one item cannot run for real in a dry run.
     */
    public function itemSettingDryRun(): ?int
    {
        foreach ($this->items as $index => $item) {
            if (array_key_exists('dry_run', $item)) {
                return $index + 1;
            }
        }

        return null;
    }

    public function mode(ToolDefinition $tool): string
    {
        if (!$this->dryRun) {
            return self::MODE_RUN;
        }

        return self::offersDryRun($tool) ? self::MODE_DRY_RUN : self::MODE_CHECK_ONLY;
    }

    /**
     * The arguments of one item as the tool receives them: dry_run is the one of the batch.
     *
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    public function argumentsFor(ToolDefinition $tool, array $item): array
    {
        return self::offersDryRun($tool) ? ['dry_run' => $this->dryRun] + $item : $item;
    }

    /**
     * What can be checked of an item without running the tool: required arguments, and the JSON
     * type of each argument, as leniently as Support\Args reads it (a numeric string is a number).
     * Unknown arguments and non-finite numbers are checked by McpServer for every call.
     *
     * @param array<mixed> $arguments
     */
    public static function schemaProblem(array $arguments, ToolDefinition $tool): ?string
    {
        foreach ($tool->required as $required) {
            if (!array_key_exists($required, $arguments) || null === $arguments[$required]) {
                return sprintf('Argument "%s" is required.', $required);
            }
        }
        foreach ($arguments as $key => $value) {
            $schema = $tool->properties[(string) $key] ?? null;
            $types = is_array($schema) ? ($schema['type'] ?? null) : null;
            if (is_string($types)) {
                $types = [$types];
            }
            if (!is_array($types) || [] === $types) {
                continue;
            }
            $matches = false;
            foreach ($types as $type) {
                if (is_string($type) && self::hasType($value, $type)) {
                    $matches = true;
                    break;
                }
            }
            if (!$matches) {
                return sprintf('Argument "%s" must be of type %s.', (string) $key, implode(' or ', array_map('strval', $types)));
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $results one entry per item, with "ok" true or false
     *
     * @return array<string, mixed>
     */
    public function answer(ToolDefinition $tool, array $results, ?int $idChange): array
    {
        $ok = count(array_filter($results, static fn (array $result): bool => true === $result['ok']));
        $mode = $this->mode($tool);
        $answer = [
            'tool' => $tool->name,
            'mode' => $mode,
            'dry_run' => $this->dryRun,
            'summary' => ['items' => count($results), 'ok' => $ok, 'failed' => count($results) - $ok],
            'items' => $results,
        ];
        $answer['next_step'] = match ($mode) {
            self::MODE_DRY_RUN => 'Nothing was changed: these are previews. Show them to the user, get their confirmation, then call again with dry_run false (fix or drop the failed items first).',
            self::MODE_CHECK_ONLY => sprintf(
                '"%s" offers no dry run: only the arguments (names, required, types) and the rights were checked, the tool did not run and nothing was changed. Its own checks (ids that exist, allowed values) run only with dry_run false. Get the user\'s confirmation first.',
                $tool->name
            ),
            default => null === $idChange
                ? 'Each item ran on its own: check the failed items, if any.'
                : sprintf('The whole batch is recorded in the history as change %1$d: change_revert with change_id %1$d undoes every item at once (run it with dry_run true first).', $idChange),
        };
        if (null !== $idChange) {
            $answer['change_id'] = $idChange;
        }

        return $answer;
    }

    private static function hasType(mixed $value, string $type): bool
    {
        return match ($type) {
            'integer' => is_int($value)
                || (is_float($value) && floor($value) === $value)
                || (is_string($value) && 1 === preg_match('/^-?\d+$/', trim($value))),
            'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric(trim($value))),
            'string' => is_string($value) || is_int($value) || is_float($value),
            'boolean' => is_bool($value) || in_array($value, [1, 0, '1', '0', 'true', 'false', 'yes', 'no'], true),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && ([] === $value || !array_is_list($value)),
            'null' => null === $value,
            default => true,
        };
    }
}
