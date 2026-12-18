<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp;

use Mintfull\MintyMcpServer\History\ObjectRights;
use Mintfull\MintyMcpServer\Mcp\Compact\CompactToolList;
use Mintfull\MintyMcpServer\Mcp\Confirmation\DryRunContract;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * Every tool and prompt of the server. Built-in providers are added first, then the modules
 * hooked on actionMintyMcpServerRegisterTools: a name already taken (or reserved) is refused,
 * so a module can never replace a built-in tool.
 *
 * @api addProvider(), add() and addPrompt() are what modules call from the hook
 */
final class ToolRegistry
{
    /**
     * Built-in tools with no right of their own. The history tools check, change set by change set,
     * every right of the tool that made the change (History\HistoryAccess).
     */
    private const CAPABILITY_FREE_TOOLS = ['shop_get_context', 'changes_list', 'change_revert', 'changes_revert_batch'];

    /** Write tools that hold no write right because they check those of the original write themselves. */
    private const SELF_AUTHORIZED_WRITE_TOOLS = ['change_revert', 'changes_revert_batch'];

    /** @var array<string, ToolDefinition> */
    private array $tools = [];

    /** @var array<string, PromptDefinition> */
    private array $prompts = [];

    /** @var array<string, true> tool and prompt names that cannot be registered */
    private array $reserved = [];

    /**
     * @param RightCatalog|null $rights when given, a tool or prompt bound to a module right the catalog does not know is refused
     */
    public function __construct(private readonly ?RightCatalog $rights = null)
    {
        foreach (CompactToolList::META_TOOLS as $name) {
            $this->reserved[$name] = true;
        }
    }

    /**
     * Registers every tool and prompt of the provider, or none: all of them are checked first, so that
     * a module whose last tool is invalid is skipped whole, as its log entry says, instead of leaving
     * the tools before it registered.
     */
    public function addProvider(ToolProviderInterface $provider): void
    {
        $tools = [];
        foreach ($provider->getTools() as $tool) {
            $checked = $this->checkedTool($tool);
            if (isset($tools[$checked->name])) {
                throw new \InvalidArgumentException(sprintf('MCP tool "%s" is already registered.', $checked->name));
            }
            $tools[$checked->name] = $checked;
        }
        $prompts = [];
        if ($provider instanceof PromptProviderInterface) {
            foreach ($provider->getPrompts() as $prompt) {
                $this->checkPrompt($prompt);
                if (isset($prompts[$prompt->name])) {
                    throw new \InvalidArgumentException(sprintf('MCP prompt "%s" is already registered.', $prompt->name));
                }
                $prompts[$prompt->name] = $prompt;
            }
        }

        $this->tools += $tools;
        $this->prompts += $prompts;
    }

    /**
     * Keeps the names of a built-in provider that is not registered on this shop (its module is
     * missing), so that no other module can take them.
     */
    public function reserveNamesOf(ToolProviderInterface $provider): void
    {
        foreach ($provider->getTools() as $tool) {
            $this->reserved[$tool->name] = true;
        }
        if ($provider instanceof PromptProviderInterface) {
            foreach ($provider->getPrompts() as $prompt) {
                $this->reserved['prompt:' . $prompt->name] = true;
            }
        }
    }

    public function addPrompt(PromptDefinition $prompt): void
    {
        $this->checkPrompt($prompt);
        $this->prompts[$prompt->name] = $prompt;
    }

    private function checkPrompt(PromptDefinition $prompt): void
    {
        // 56 characters at most: audited as "prompt:<name>" in a 64-character column.
        if (1 !== preg_match('/^[a-z][a-z0-9_]{1,55}\z/', $prompt->name)) {
            throw new \InvalidArgumentException(sprintf('Invalid MCP prompt name "%s".', $prompt->name));
        }
        if (isset($this->prompts[$prompt->name]) || isset($this->reserved['prompt:' . $prompt->name])) {
            throw new \InvalidArgumentException(sprintf('MCP prompt "%s" is already registered.', $prompt->name));
        }
        if ([] === $prompt->capabilities) {
            throw new \InvalidArgumentException(sprintf('Prompt "%s" must require a capability.', $prompt->name));
        }
        // prompts/list carries the arguments as they are: a malformed entry would break the list for every prompt.
        foreach ($prompt->arguments as $argument) {
            if (!is_array($argument) || !is_string($argument['name'] ?? null) || '' === $argument['name']
                || !is_string($argument['description'] ?? null) || !is_bool($argument['required'] ?? null)
            ) {
                throw new \InvalidArgumentException(sprintf('Prompt "%s" has an argument without a name, a description and a boolean "required".', $prompt->name));
            }
        }
        $this->assertKnownRights('Prompt', $prompt->name, $prompt->capabilities);
    }

    public function prompt(string $name): ?PromptDefinition
    {
        return $this->prompts[$name] ?? null;
    }

    /**
     * Prompts whose every step the caller may run.
     *
     * @return list<PromptDefinition>
     */
    public function promptsFor(AuthContext $context): array
    {
        return array_values(array_filter(
            $this->prompts,
            static fn (PromptDefinition $prompt): bool => self::allows($context, $prompt->capabilities)
        ));
    }

    public function add(ToolDefinition $tool): void
    {
        $checked = $this->checkedTool($tool);
        $this->tools[$checked->name] = $checked;
    }

    /**
     * The tool as it is registered, once every check passed. Registers nothing.
     */
    private function checkedTool(ToolDefinition $tool): ToolDefinition
    {
        if (1 !== preg_match('/^[a-z][a-z0-9_]{1,63}\z/', $tool->name)) {
            throw new \InvalidArgumentException(sprintf('Invalid MCP tool name "%s".', $tool->name));
        }
        if (isset($this->tools[$tool->name]) || isset($this->reserved[$tool->name])) {
            throw new \InvalidArgumentException(sprintf('MCP tool "%s" is already registered.', $tool->name));
        }
        // Only the built-in context tool is capability-free: anything else, including tools added by other
        // modules, must be bound to a right the administrator and the employee profile control.
        if (null === $tool->capability && !in_array($tool->name, self::CAPABILITY_FREE_TOOLS, true)) {
            throw new \InvalidArgumentException(sprintf('Tool "%s" must require a capability.', $tool->name));
        }
        // A tool that changes the shop must be bound to a write right: otherwise a token holding read rights only
        // could change the shop, and the read-only runner of the compact mode would be the only barrier left.
        if (!$tool->readOnly && !in_array($tool->name, self::SELF_AUTHORIZED_WRITE_TOOLS, true) && [] === array_filter($tool->requiredCapabilities(), static fn (RightInterface $right): bool => $right->isWrite())) {
            throw new \InvalidArgumentException(sprintf('Tool "%s" changes the shop (readOnly: false) but requires no write right (create, update or delete).', $tool->name));
        }
        self::assertValidSchema($tool);
        $this->assertKnownRights('Tool', $tool->name, $tool->requiredCapabilities());
        $this->assertValidObjectRights($tool);

        // A write that offers a dry run gets the confirmation_token argument its dry_run=false calls need (McpServer).
        return DryRunContract::withConfirmationArgument($tool);
    }

    public function get(string $name): ?ToolDefinition
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * Tools the caller is allowed to use: the others are not even listed.
     *
     * @return list<ToolDefinition>
     */
    public function visibleFor(AuthContext $context): array
    {
        return array_values(array_filter(
            $this->tools,
            static fn (ToolDefinition $tool): bool => self::allows($context, $tool->requiredCapabilities())
        ));
    }

    public function isVisibleFor(ToolDefinition $tool, AuthContext $context): bool
    {
        return ($this->tools[$tool->name] ?? null) === $tool && self::allows($context, $tool->requiredCapabilities());
    }

    /**
     * @return list<ToolDefinition>
     */
    public function all(): array
    {
        return array_values($this->tools);
    }

    /**
     * @param array<RightInterface> $rights
     */
    private static function allows(AuthContext $context, array $rights): bool
    {
        foreach ($rights as $right) {
            if (!$context->can($right)) {
                return false;
            }
        }

        return true;
    }

    /**
     * tools/list sends every input schema as it is, and an AI client refuses the whole list when one of
     * them is malformed: a faulty tool is refused here instead of taking the other tools down with it.
     */
    private static function assertValidSchema(ToolDefinition $tool): void
    {
        if ([] !== $tool->properties && array_is_list($tool->properties)) {
            throw new \InvalidArgumentException(sprintf('Tool "%s": properties must map each argument name to its JSON Schema.', $tool->name));
        }
        foreach ($tool->properties as $name => $schema) {
            if (!is_string($name) || 1 !== preg_match('/^[A-Za-z0-9_.-]{1,64}\z/', $name) || !is_array($schema)) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": invalid argument "%s" (name of 64 characters at most, JSON Schema as an array).', $tool->name, $name));
            }
        }
        if (!array_is_list($tool->required)) {
            throw new \InvalidArgumentException(sprintf('Tool "%s": required must be a list of argument names.', $tool->name));
        }
        foreach ($tool->required as $name) {
            if (!is_string($name) || !array_key_exists($name, $tool->properties)) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": required argument "%s" is not in its properties.', $tool->name, is_scalar($name) ? (string) $name : gettype($name)));
            }
        }
    }

    /**
     * ToolDefinition::$objectRights only covers ObjectModel classes of modules: a core class keeps the rule
     * of History\ObjectRights, which a tool cannot loosen. The class is matched exactly as get_class()
     * names it (MyObject::class), and the right must be a write right the catalog knows.
     */
    private function assertValidObjectRights(ToolDefinition $tool): void
    {
        if ([] === $tool->objectRights) {
            return;
        }
        if ($tool->readOnly) {
            throw new \InvalidArgumentException(sprintf('Tool "%s": objectRights is for tools that create objects (readOnly: false).', $tool->name));
        }
        $rights = [];
        foreach ($tool->objectRights as $class => $entry) {
            if (!is_string($class) || 1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $class)) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": objectRights must map class names, as MyObject::class gives them (no leading backslash), to their rights.', $tool->name));
            }
            if (ObjectRights::hasOwnRule($class) || self::isCoreClass($class)) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": objectRights cannot cover the PrestaShop class "%s", whose undo rules are fixed (History\\ObjectRights).', $tool->name, $class));
            }
            if (!is_array($entry) || ['delete'] !== array_keys($entry)) {
                throw new \InvalidArgumentException(sprintf(
                    'Tool "%s": objectRights of "%s" takes one key, "delete": the right an undo of its creation checks. A deletion of a module object is never undoable, so no "create" right applies.',
                    $tool->name,
                    $class
                ));
            }
            if (!$entry['delete'] instanceof RightInterface || !$entry['delete']->isWrite()) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": the "delete" right of "%s" in objectRights must be a write right (create, update or delete).', $tool->name, $class));
            }
            $rights[] = $entry['delete'];
        }
        $this->assertKnownRights('Tool', $tool->name, $rights);
    }

    /**
     * Classes of PrestaShop itself: the namespaced ones, and the legacy ones, each defined as an
     * override of its XxxCore class.
     */
    private static function isCoreClass(string $class): bool
    {
        if (str_starts_with($class, 'PrestaShop\\') || str_starts_with($class, 'PrestaShopBundle\\')) {
            return true;
        }

        return !str_contains($class, '\\') && class_exists($class . 'Core');
    }

    /**
     * A module right that was not declared in actionMintyMcpServerRegisterRights (or whose module is
     * gone) would make the tool invisible forever: refuse it loudly instead.
     *
     * @param array<RightInterface> $rights
     */
    private function assertKnownRights(string $kind, string $name, array $rights): void
    {
        if (null === $this->rights) {
            return;
        }
        foreach ($rights as $right) {
            if (!$right instanceof Capability && !$this->rights->has($right)) {
                throw new \InvalidArgumentException(sprintf('%s "%s" requires the right "%s", which no module declared in the actionMintyMcpServerRegisterRights hook.', $kind, $name, $right->id()));
            }
        }
    }
}
