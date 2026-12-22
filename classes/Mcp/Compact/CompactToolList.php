<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Compact;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Mcp\Confirmation\WriteConfirmation;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * "Compact list of tools": tools/list carries shop_get_context and four tools that search the
 * others and run them (one write on up to WriteBatch::MAX_ITEMS items for the batch runner), instead of a hundred tools that weigh on every request of the AI client
 * (and exceed the cap of some clients).
 *
 * Nothing else changes: a runner only reaches the tools the caller may see, then the call goes
 * through the same checks, rate limit and audit as a direct call (McpServer), under the name of
 * the tool actually run. The runners answer whatever the mode, so a client that read the compact
 * list before the administrator switched it off keeps working until it reads the list again; the
 * other way round, a direct call by name keeps working in compact mode.
 */
final class CompactToolList
{
    public const SEARCH_TOOL = 'shop_search_tools';
    public const READ_TOOL = 'shop_run_read_tool';
    public const WRITE_TOOL = 'shop_run_write_tool';
    public const BATCH_TOOL = 'shop_run_write_batch';
    public const META_TOOLS = [self::SEARCH_TOOL, self::READ_TOOL, self::WRITE_TOOL, self::BATCH_TOOL];

    /** Tools listed as themselves in compact mode. */
    public const PINNED = ['shop_get_context'];

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly ToolSearch $search = new ToolSearch(),
    ) {
    }

    public static function isMetaTool(string $name): bool
    {
        return in_array($name, self::META_TOOLS, true);
    }

    /**
     * tools/list in compact mode: the pinned tools the caller may use, then the four tools.
     *
     * @return list<ToolDefinition>
     */
    public function listFor(AuthContext $context): array
    {
        $listed = [];
        foreach (self::PINNED as $name) {
            $tool = $this->registry->get($name);
            if (null !== $tool && $this->registry->isVisibleFor($tool, $context)) {
                $listed[] = $tool;
            }
        }

        return array_merge($listed, [$this->searchTool(), $this->runnerTool(false), $this->runnerTool(true), $this->batchTool()]);
    }

    public function definition(string $name): ?ToolDefinition
    {
        return match ($name) {
            self::SEARCH_TOOL => $this->searchTool(),
            self::READ_TOOL => $this->runnerTool(false),
            self::WRITE_TOOL => $this->runnerTool(true),
            self::BATCH_TOOL => $this->batchTool(),
            default => null,
        };
    }

    /**
     * The tool a runner names, when the caller may use it: an unknown tool and a tool out of
     * reach get the same answer, so that the runners cannot be used to map the shop.
     */
    public function target(string $name, AuthContext $context): ?ToolDefinition
    {
        $tool = $this->registry->get($name);

        return null !== $tool && $this->registry->isVisibleFor($tool, $context) ? $tool : null;
    }

    public static function runnerFor(ToolDefinition $tool): string
    {
        return $tool->readOnly ? self::READ_TOOL : self::WRITE_TOOL;
    }

    /**
     * Put before the text of a prompt in compact mode: the tools it names are not in the list.
     */
    public function promptPreamble(string $promptText): string
    {
        $read = [];
        $write = [];
        foreach ($this->registry->all() as $tool) {
            if (in_array($tool->name, self::PINNED, true) || 1 !== preg_match('/(?<![a-z0-9_])' . preg_quote($tool->name, '/') . '(?![a-z0-9_])/', $promptText)) {
                continue;
            }
            if ($tool->readOnly) {
                $read[] = $tool->name;
            } else {
                $write[] = $tool->name;
            }
        }

        $lines = [sprintf(
            'Compact tool list: apart from %s, the tools named below are not in your list of tools. Find a tool and its parameters with %s, then run it by its exact name:',
            implode(', ', self::PINNED),
            self::SEARCH_TOOL
        )];
        if ([] !== $read) {
            $lines[] = sprintf('- with %s (read only): %s', self::READ_TOOL, implode(', ', $read));
        }
        if ([] !== $write) {
            $lines[] = sprintf('- with %s (changes the shop, confirm with the user first): %s', self::WRITE_TOOL, implode(', ', $write));
        }
        if ([] === $read && [] === $write) {
            $lines[] = sprintf('- with %s for tools that only read, %s for tools that change the shop.', self::READ_TOOL, self::WRITE_TOOL);
        }

        return implode("\n", $lines) . "\n\n";
    }

    public static function instructions(): string
    {
        return sprintf(
            'The tools are listed in compact form: call %s directly; find the other tools with %s, then run them with %s (tools that only read) or %s (tools that change the shop). '
            . 'To apply the same write tool to several objects (up to %d), use %s: one dry run of every item, one confirmation, one run; each item is recorded in the history like a direct call. A tool the search does not return is not available on this connection.',
            implode(', ', self::PINNED),
            self::SEARCH_TOOL,
            self::READ_TOOL,
            self::WRITE_TOOL,
            WriteBatch::MAX_ITEMS,
            self::BATCH_TOOL
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function search(Args $args, AuthContext $context): array
    {
        $query = trim((string) $args->string('query', '', 200));
        $limit = (int) $args->int('limit', ToolSearch::DEFAULT_LIMIT, 1, ToolSearch::MAX_LIMIT);

        $candidates = array_values(array_filter(
            $this->registry->visibleFor($context),
            static fn (ToolDefinition $tool): bool => !in_array($tool->name, self::PINNED, true)
        ));
        $found = $this->search->search($query, $candidates, $limit);

        return [
            'query' => $query,
            'tools_available' => count($candidates),
            'count' => count($found),
            'tools' => array_map(static fn (array $result): array => $result['tool']->toMcpArray() + [
                'run_with' => self::runnerFor($result['tool']),
            ], $found),
            'how_to_run' => sprintf(
                'Call %s (read-only tools) or %s (tools that change the shop) with {"name": "<tool name>", "arguments": {...}}, the arguments following the inputSchema of the tool. '
                . 'For the same write on several objects, call %s with {"name": "<tool name>", "items": [{...}, ...]} (%d items at most).',
                self::READ_TOOL,
                self::WRITE_TOOL,
                self::BATCH_TOOL,
                WriteBatch::MAX_ITEMS
            ),
        ] + ([] === $found ? ['hint' => 'No tool matches these words on this connection. Try other words (English works best), or an empty query to list the tools available.'] : []);
    }

    private function searchTool(): ToolDefinition
    {
        return new ToolDefinition(
            self::SEARCH_TOOL,
            'Search the shop tools',
            'Find the shop tools this connection may use, best match first: describe the action and the object in a few words, '
            . 'e.g. "update product price", "orders awaiting shipment", "commandes en attente". Returns each tool with its description, input schema and annotations. '
            . 'Then run it with ' . self::READ_TOOL . ' (read-only tools) or ' . self::WRITE_TOOL . ' (tools that change the shop). An empty query lists the tools available.',
            [
                'query' => ['type' => 'string', 'description' => 'A few words: action and object, in English or French.', 'maxLength' => 200],
                'limit' => ['type' => 'integer', 'description' => 'Number of tools to return.', 'minimum' => 1, 'maximum' => ToolSearch::MAX_LIMIT, 'default' => ToolSearch::DEFAULT_LIMIT],
            ],
            [],
            null,
            fn (Args $args, AuthContext $context): array => $this->search($args, $context),
            logArguments: false
        );
    }

    private function batchTool(): ToolDefinition
    {
        // McpServer runs each item itself, through the same path as shop_run_write_tool.
        $handler = static function (): array {
            throw new InvalidArgumentsException('This tool is run by the MCP server itself.');
        };

        return new ToolDefinition(
            self::BATCH_TOOL,
            'Run one write tool on several items',
            'Run the same shop tool that changes data on 1 to ' . WriteBatch::MAX_ITEMS . ' items in one call, e.g. the same price change on 20 products, so that the user confirms once. '
            . 'dry_run is true by default: when the tool offers dry_run, every item runs as a dry run and its preview is returned (each preview reads the shop as it is now, so several items on the same object do not add up: two "+10 %" on a price of 10 each preview 11, the real run gives 12.10); otherwise nothing runs and only the declared rights and the argument schema are checked (the checks on the objects and the shop run only for real). '
            . 'Show the previews, get the user\'s confirmation, then call again with dry_run false and, when the shop requires it, the confirmation_token of the dry run, which covers only the items that went through it (positions in confirmation_covers): every item runs, a failing item does not stop the others, and each item is its own change of the history (the answer gives the change_ids to undo with changes_revert_batch, and says which items cannot be undone). '
            . 'A dry run counts as one call for the rate limit, and the items previewed per minute have the same limit, counted apart; in a real run each item counts as one call. The batch stops at the limit or when the request runs out of time, returning the positions of the items not run, to send again (with the new confirmation_token of that answer when the shop requires one). If a real run returns no answer (timeout, lost connection), some items may have been saved: check changes_list before sending anything again. Refuses read-only tools: use ' . self::READ_TOOL . ' for them.',
            [
                'name' => ['type' => 'string', 'description' => 'Exact name of a write tool, as returned by ' . self::SEARCH_TOOL . '.', 'maxLength' => 64],
                'items' => [
                    'type' => 'array',
                    'description' => 'Arguments of each run of the tool, following its inputSchema, without dry_run and confirmation_token (set them once, on the batch).',
                    'minItems' => 1,
                    'maxItems' => WriteBatch::MAX_ITEMS,
                    'items' => ['type' => 'object', 'additionalProperties' => true],
                ],
                'dry_run' => ['type' => 'boolean', 'description' => 'true (default): previews or checks only, nothing is changed. false: runs every item.', 'default' => true],
                WriteConfirmation::ARGUMENT => [
                    'type' => 'string',
                    'description' => sprintf('With dry_run=false: the confirmation_token of the answer that covers these items, sent unchanged and in the same order (single use, valid %d minutes). Ignored with dry_run=true.', intdiv(WriteConfirmation::TTL_SECONDS, 60)),
                    'maxLength' => 64,
                ],
            ],
            ['name', 'items'],
            null,
            $handler,
            readOnly: false,
            destructive: true,
            idempotent: false,
            logArguments: false,
            // It runs any write tool, those that reach outside the shop included.
            openWorld: true
        );
    }

    private function runnerTool(bool $write): ToolDefinition
    {
        $properties = [
            'name' => ['type' => 'string', 'description' => 'Exact name of the tool, as returned by ' . self::SEARCH_TOOL . '.', 'maxLength' => 64],
            'arguments' => ['type' => 'object', 'description' => 'Arguments of the tool, following its inputSchema.', 'additionalProperties' => true],
        ];
        // McpServer runs the target itself (checks, rate limit and audit under the real name).
        $handler = static function (): array {
            throw new InvalidArgumentsException('This tool is run by the MCP server itself.');
        };

        return $write
            ? new ToolDefinition(
                self::WRITE_TOOL,
                'Run a tool that changes the shop',
                'Run a shop tool that creates, changes or deletes data, found with ' . self::SEARCH_TOOL . '. '
                . 'Summarise the change and get the user\'s confirmation first; when the tool offers dry_run, run it with dry_run=true first, '
                . 'then with the same arguments, dry_run=false and the confirmation_token the dry run returned. Refuses read-only tools: use ' . self::READ_TOOL . ' for them.',
                $properties,
                ['name'],
                null,
                $handler,
                readOnly: false,
                destructive: true,
                idempotent: false,
                logArguments: false,
                // It runs any write tool, those that reach outside the shop included.
                openWorld: true
            )
            : new ToolDefinition(
                self::READ_TOOL,
                'Run a read-only tool',
                'Run a shop tool that only reads, found with ' . self::SEARCH_TOOL . '. Refuses tools that change the shop: use ' . self::WRITE_TOOL . ' for them.',
                $properties,
                ['name'],
                null,
                $handler,
                logArguments: false,
                openWorld: $this->hasOpenWorldReadTool()
            );
    }

    /**
     * The read-only tools of the module stay inside the shop, but one added by another module may not:
     * the read runner is then announced as open world, as the tool itself is in the full list.
     */
    private function hasOpenWorldReadTool(): bool
    {
        foreach ($this->registry->all() as $tool) {
            if ($tool->readOnly && $tool->openWorld) {
                return true;
            }
        }

        return false;
    }
}
