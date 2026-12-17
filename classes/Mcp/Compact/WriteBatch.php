<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Compact;

use Mintfull\MintyMcpServer\Mcp\Confirmation\ConfirmationRefusal;
use Mintfull\MintyMcpServer\Mcp\Confirmation\IssuedConfirmation;
use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmation;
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
        public readonly ?string $confirmationToken = null,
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

        $confirmationToken = $arguments[WriteConfirmation::ARGUMENT] ?? null;
        if (null !== $confirmationToken && !is_string($confirmationToken)) {
            return sprintf('Argument "%s" must be a string.', WriteConfirmation::ARGUMENT);
        }

        return new self($name, $parsed, $dryRun, $confirmationToken);
    }

    public static function offersDryRun(ToolDefinition $tool): bool
    {
        return array_key_exists('dry_run', $tool->properties);
    }

    /**
     * The 1-based position of the first item that sets dry_run or confirmation_token itself: the
     * batch decides them for every item, so that one item cannot run for real in a dry run.
     */
    public function itemSetting(string $argument): ?int
    {
        foreach ($this->items as $index => $item) {
            if (array_key_exists($argument, $item)) {
                return $index + 1;
            }
        }

        return null;
    }

    /**
     * What a confirmation token of a batch confirms (scope: the batch tool): the tool and these items,
     * in this order.
     *
     * @param list<int>|null $indexes 0-based positions, null for every item
     *
     * @return array{name: string, items: list<array<string, mixed>>}
     */
    public function confirmedArguments(?array $indexes = null): array
    {
        $items = null === $indexes ? $this->items : array_map(fn (int $index): array => $this->items[$index], $indexes);

        return ['name' => $this->tool, 'items' => $items];
    }

    /**
     * The 0-based positions of the items that went through.
     *
     * @param list<array<string, mixed>> $results
     *
     * @return list<int>
     */
    public static function succeeded(array $results): array
    {
        $indexes = [];
        foreach ($results as $result) {
            if (true === $result['ok']) {
                $indexes[] = (int) $result['index'];
            }
        }

        return $indexes;
    }

    /**
     * The 0-based positions of the items a dry run can have confirmed: those that went through and do
     * not say that their write would be refused.
     *
     * @param list<array<string, mixed>> $results
     *
     * @return list<int>
     */
    public static function confirmable(array $results): array
    {
        return self::succeeded(array_values(array_filter(
            $results,
            static fn (array $result): bool => !WriteConfirmation::wouldBeRefused((array) ($result['result'] ?? []))
        )));
    }

    /**
     * How to fix a real run refused for lack of a valid confirmation_token. Never "send the same batch
     * again" once a token is spent: the items already saved would be written twice.
     */
    public static function refusalHint(ConfirmationRefusal $refusal): string
    {
        if (ConfirmationRefusal::USED === $refusal) {
            return 'Find in changes_list which items were saved, leave them out, then run the batch again with dry_run true for the others: its answer gives a new confirmation_token.';
        }
        if (ConfirmationRefusal::OTHER_ARGUMENTS === $refusal) {
            return 'Send exactly the items the token covers, unchanged and in the same order (confirmation_covers in the answer that gave it), or run the batch with dry_run true for the new list of items.';
        }

        return $refusal->hint(CompactToolList::BATCH_TOOL);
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
     * @param IssuedConfirmation|null $confirmation token of the items that went through (dry run) or
     *                                              of the items not run (real run)
     * @param bool $confirmationRequired whether a real run needs a token on this shop
     *
     * @return array<string, mixed>
     */
    public function answer(
        ToolDefinition $tool,
        array $results,
        array $notRun = [],
        ?string $notRunReason = null,
        ?IssuedConfirmation $confirmation = null,
        bool $confirmationRequired = false,
    ): array {
        $succeeded = self::succeeded($results);
        $ok = count($succeeded);
        $confirmable = self::confirmable($results);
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
        if (null !== $confirmation) {
            $answer[WriteConfirmation::ARGUMENT] = $confirmation->token;
            $answer['confirmation_expires_at'] = $confirmation->expiresAt->format(\DateTimeInterface::ATOM);
            $answer['confirmation_covers'] = self::positions(self::MODE_RUN === $mode ? $notRun : $confirmable);
        }

        $steps = [match ($mode) {
            self::MODE_DRY_RUN => 'Nothing was changed: these are previews. Each item is previewed against the shop as it is now: several items on the same object do not add up '
                . '(two "+10 %" on a price of 10 each preview 11, the real run gives 12.10). Show them to the user, get their confirmation, then ' . $this->howToRun($confirmable, $confirmation, $confirmationRequired),
            self::MODE_CHECK_ONLY => sprintf(
                '"%s" offers no dry run: it did not run and nothing was changed. Only the declared rights of the tool and its argument schema (names, required, types) were checked; '
                . 'the checks on the objects and the shop (ids that exist, allowed values, shop context) run only on the real call. Get the user\'s confirmation, then %s',
                $tool->name,
                $this->howToRun($confirmable, $confirmation, $confirmationRequired)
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
                'positions' => self::positions($notRun),
            ];
            $steps[] = sprintf(
                '%d item(s) were not run (%s) and changed nothing: call %s again with the items at the positions of not_run (1 = first item sent)%s.',
                count($notRun),
                self::NOT_RUN_RATE_LIMITED === $notRunReason ? 'rate limit reached, wait one minute' : 'time budget of the request reached',
                CompactToolList::BATCH_TOOL,
                self::MODE_RUN === $mode ? self::howToFinish($confirmation, $confirmationRequired) : ''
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
     * End of "get their confirmation, then": how a dry run is applied.
     *
     * @param list<int> $confirmable
     */
    private function howToRun(array $confirmable, ?IssuedConfirmation $confirmation, bool $required): string
    {
        if (!$required) {
            return 'call again with dry_run false (fix or drop first the items that failed or would be refused).';
        }
        if ([] === $confirmable) {
            return 'fix the items and run the dry run again: no item went through, or each would be refused, so there is no confirmation_token.';
        }
        if (null === $confirmation) {
            return 'run the dry run again: no confirmation_token could be issued, so the batch cannot be run yet.';
        }

        return sprintf(
            'call again with %s, dry_run false and confirmation_token "%s" (single use, valid until %s).',
            count($confirmable) === count($this->items)
                ? 'the same items'
                : sprintf('only the items at positions %s, unchanged and in this order (the others were not previewed, or would be refused: each needs its own dry run)', implode(', ', self::positions($confirmable))),
            $confirmation->token,
            $confirmation->expiresAt->format(\DateTimeInterface::ATOM)
        );
    }

    /**
     * How the items a real run left out are sent again.
     */
    private static function howToFinish(?IssuedConfirmation $confirmation, bool $required): string
    {
        if (!$required) {
            return ' and the same dry_run';
        }
        if (null === $confirmation) {
            return ', with dry_run true first to get a new confirmation_token';
        }

        return sprintf(
            ', unchanged and in this order, dry_run false and confirmation_token "%s" (already confirmed by the user with the first call; single use, valid until %s)',
            $confirmation->token,
            $confirmation->expiresAt->format(\DateTimeInterface::ATOM)
        );
    }

    /**
     * @param list<int> $indexes 0-based
     *
     * @return list<int> 1-based, as the client reads them
     */
    private static function positions(array $indexes): array
    {
        return array_map(static fn (int $index): int => $index + 1, $indexes);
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
