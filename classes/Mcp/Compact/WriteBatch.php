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

    /** Longest a batch runs items, in seconds, when max_execution_time allows more (see timeBudget()). */
    public const MAX_TIME_BUDGET = 25.0;

    /** Serialized items above this: the largest results are replaced by their size, the rest is kept. */
    public const MAX_ANSWER_BYTES = 262_144;

    public const MODE_DRY_RUN = 'dry_run';
    public const MODE_CHECK_ONLY = 'checked_only';
    public const MODE_RUN = 'run';

    /** Why items were not run (they are returned as not_run, to send again). */
    public const NOT_RUN_TIME_BUDGET = 'time_budget';
    public const NOT_RUN_RATE_LIMITED = 'rate_limited';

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
     * null reads as Support\Args reads it: an optional argument sent as null is absent (clients
     * in strict mode send every optional field as null), and a required one is missing unless its
     * schema type includes "null" (a required nullable parameter such as ?string $note).
     *
     * @param array<mixed> $arguments
     */
    public static function schemaProblem(array $arguments, ToolDefinition $tool): ?string
    {
        foreach ($tool->required as $required) {
            if (!array_key_exists($required, $arguments)
                || (null === $arguments[$required] && !in_array('null', self::typesOf($tool, $required), true))
            ) {
                return sprintf('Argument "%s" is required.', $required);
            }
        }
        foreach ($arguments as $key => $value) {
            $key = (string) $key;
            if (null === $value && !in_array($key, $tool->required, true)) {
                continue;
            }
            $types = self::typesOf($tool, $key);
            if ([] === $types) {
                continue;
            }
            $matches = false;
            foreach ($types as $type) {
                if (self::hasType($value, $type)) {
                    $matches = true;
                    break;
                }
            }
            if (!$matches) {
                return sprintf('Argument "%s" must be of type %s.', $key, implode(' or ', $types));
            }
        }

        return null;
    }

    /**
     * The JSON types the schema of one argument declares, none when it declares no type.
     *
     * @return list<string>
     */
    private static function typesOf(ToolDefinition $tool, string $key): array
    {
        $schema = $tool->properties[$key] ?? null;
        $types = is_array($schema) ? ($schema['type'] ?? null) : null;
        if (is_string($types)) {
            return [$types];
        }

        return is_array($types) ? array_values(array_filter($types, 'is_string')) : [];
    }

    /**
     * Half of max_execution_time, between 5 and MAX_TIME_BUDGET seconds (the rule of
     * Order\OrderDocumentExporter::timeBudget()), counted from the start of the request: the
     * answer is written after the last item, which may be longer than the ones before it.
     */
    public static function timeBudget(int $maxExecutionTime): float
    {
        if ($maxExecutionTime <= 0) {
            return self::MAX_TIME_BUDGET;
        }

        return max(5.0, min(self::MAX_TIME_BUDGET, $maxExecutionTime / 2));
    }

    /**
     * @param list<array<string, mixed>> $results one entry per item run, with "ok" true or false,
     *                                            and "change_id" / "undoable" when it was recorded
     * @param list<int> $notRun 0-based positions of the items that were not run
     * @param string|null $notRunReason self::NOT_RUN_*
     *
     * @return array<string, mixed>
     */
    public function answer(ToolDefinition $tool, array $results, array $notRun = [], ?string $notRunReason = null): array
    {
        $ok = count(array_filter($results, static fn (array $result): bool => true === $result['ok']));
        $mode = $this->mode($tool);
        [$results, $truncated] = self::withinAnswerBudget($results);

        $changeIds = [];
        $undoableIds = [];
        $blocked = [];
        foreach ($results as $result) {
            if (!is_int($result['change_id'] ?? null)) {
                continue;
            }
            $changeIds[] = $result['change_id'];
            if (true === ($result['undoable'] ?? false)) {
                $undoableIds[] = $result['change_id'];
            } else {
                $blocked[] = sprintf('item %d (change %d: %s)', (int) $result['index'] + 1, $result['change_id'], (string) ($result['undo_blocker'] ?? 'not undoable'));
            }
        }

        $answer = [
            'tool' => $tool->name,
            'mode' => $mode,
            'dry_run' => $this->dryRun,
            'summary' => ['items' => count($this->items), 'ok' => $ok, 'failed' => count($results) - $ok, 'not_run' => count($notRun)],
            'items' => $results,
        ];
        if (self::MODE_RUN === $mode) {
            $answer['change_ids'] = $changeIds;
        }

        $steps = [match ($mode) {
            self::MODE_DRY_RUN => 'Nothing was changed: these are previews. Each item is previewed against the shop as it is now: several items on the same object do not add up '
                . '(two "+10 %" on a price of 10 each preview 11, the real run gives 12.10). Show them to the user, get their confirmation, then call again with dry_run false (fix or drop the failed items first).',
            self::MODE_CHECK_ONLY => sprintf(
                '"%s" offers no dry run: it did not run and nothing was changed. Only the declared rights of the tool and its argument schema (names, required, types) were checked; '
                . 'the checks on the objects and the shop (ids that exist, allowed values, shop context) run only on the real call, with dry_run false. Get the user\'s confirmation first.',
                $tool->name
            ),
            default => [] === $changeIds
                ? 'Nothing was recorded in the history for these items (the tool is not recorded, or nothing changed).'
                : 'Each item is its own change of the history.',
        }];
        if ([] !== $undoableIds) {
            $steps[] = sprintf(
                'To undo the batch: changes_revert_batch with change_ids [%s] (run it with dry_run true first); change_revert undoes one item.',
                implode(', ', $undoableIds)
            );
        }
        if ([] !== $blocked) {
            $steps[] = 'These items cannot be undone from the history: ' . implode('; ', $blocked) . '.';
        }
        if (self::MODE_RUN === $mode && $ok < count($results)) {
            $steps[] = 'Check the failed items: the others were saved.';
        }
        if ([] !== $notRun) {
            $answer['not_run'] = [
                'reason' => $notRunReason,
                // Positions only: the client holds the items, and the answer stays bounded.
                'positions' => array_map(static fn (int $index): int => $index + 1, $notRun),
            ];
            $steps[] = sprintf(
                '%d item(s) were not run (%s) and changed nothing: call %s again with the items at the positions of not_run (1 = first item sent)%s.',
                count($notRun),
                self::NOT_RUN_RATE_LIMITED === $notRunReason ? 'rate limit reached, wait one minute' : 'time budget of the request reached',
                CompactToolList::BATCH_TOOL,
                self::MODE_RUN === $mode ? ' and the same dry_run' : ''
            );
        }
        if ($truncated > 0) {
            $answer['results_truncated'] = $truncated;
            $steps[] = sprintf('The answer was too large: %d result(s) were replaced by {"truncated": true, "bytes": N}; status, errors and change ids are complete.', $truncated);
        }
        $answer['next_step'] = implode(' ', $steps);

        return $answer;
    }

    /**
     * Keeps the serialized items under MAX_ANSWER_BYTES by replacing the largest results with
     * their size, largest first. Status, errors and change ids are never cut.
     *
     * @param list<array<string, mixed>> $results
     *
     * @return array{0: list<array<string, mixed>>, 1: int} the results, and how many were cut
     */
    public static function withinAnswerBudget(array $results): array
    {
        $sizes = [];
        foreach ($results as $position => $result) {
            if (array_key_exists('result', $result)) {
                $sizes[$position] = strlen((string) json_encode($result['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
            }
        }
        $total = strlen((string) json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        arsort($sizes);
        $cut = 0;
        foreach ($sizes as $position => $bytes) {
            if ($total <= self::MAX_ANSWER_BYTES) {
                break;
            }
            $results[$position]['result'] = ['truncated' => true, 'bytes' => $bytes];
            $total -= $bytes;
            ++$cut;
        }

        return [$results, $cut];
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
