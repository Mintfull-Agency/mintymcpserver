<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp;

use Mintfull\MintyMcpServer\History\CoreTables;
use Mintfull\MintyMcpServer\History\DeclaredTables;
use Mintfull\MintyMcpServer\History\ObjectRights;
use Mintfull\MintyMcpServer\History\TableRow;
use Mintfull\MintyMcpServer\History\UndoPolicy;
use Mintfull\MintyMcpServer\Mcp\Compact\CompactToolList;
use Mintfull\MintyMcpServer\Mcp\Confirmation\DryRunContract;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\ExtensionRight;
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

    /** @var array<string, string> module tables declared by tools (ToolDefinition::$tables) => their module */
    private array $tables = [];

    /**
     * @param RightCatalog|null $rights when given, a tool or prompt bound to a module right the catalog does not know is refused
     * @param string|null $modulesDir where the classes named in objectRights must be defined (_PS_MODULE_DIR_ by default)
     */
    public function __construct(private readonly ?RightCatalog $rights = null, private readonly ?string $modulesDir = null)
    {
        foreach (CompactToolList::META_TOOLS as $name) {
            $this->reserved[$name] = true;
        }
    }

    /**
     * All or nothing: when one tool or prompt of the provider is refused, none of them is registered,
     * so that a provider the log reports as skipped does not leave part of its tools behind.
     */
    public function addProvider(ToolProviderInterface $provider): void
    {
        $tools = $this->tools;
        $prompts = $this->prompts;
        $tables = $this->tables;
        try {
            foreach ($provider->getTools() as $tool) {
                $this->add($tool);
            }
            if ($provider instanceof PromptProviderInterface) {
                foreach ($provider->getPrompts() as $prompt) {
                    $this->addPrompt($prompt);
                }
            }
        } catch (\Throwable $e) {
            $this->tools = $tools;
            $this->prompts = $prompts;
            $this->tables = $tables;
            DeclaredTables::set($this->tables);

            throw $e;
        }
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

        $this->prompts[$prompt->name] = $prompt;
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
        $module = $this->assertValidTables($tool);

        // A write that offers a dry run gets the confirmation_token argument its dry_run=false calls need (McpServer).
        $this->tools[$tool->name] = DryRunContract::withConfirmationArgument($tool);
        foreach ($tool->tables as $table) {
            $this->tables[$table] = (string) $module;
        }
        if ([] !== $tool->tables) {
            DeclaredTables::set($this->tables);
        }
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
     * objectRights name ObjectModel classes of the tool's module, as get_class() gives them, each with
     * the write right of that module an undo of its creation requires. The module is the one of the
     * tool's own right, which RightRegistrar binds to the module that declared it, and the class must be
     * defined in that module's directory: a tool can neither lower the undo right of a core class
     * (Employee, Order...) nor the one of another module's class. Classes the server sets the undo
     * rights of itself are refused too: a module can neither lower them nor make a created customer
     * account removable.
     */
    private function assertValidObjectRights(ToolDefinition $tool): void
    {
        foreach ($tool->objectRights as $class => $rights) {
            $class = (string) $class;
            $module = $tool->capability instanceof ExtensionRight ? $tool->capability->module() : null;
            if (1 !== preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $class) || ObjectRights::isCovered($class)
                || null === $module || !$this->isObjectModelOf($class, $module)
            ) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": objectRights only takes ObjectModel classes defined in the directory of the module of its right, written as get_class() gives them; "%s" is not one.', $tool->name, $class));
            }
            if (!is_array($rights) || ['delete'] !== array_keys($rights) || !$rights['delete'] instanceof ExtensionRight
                || !$rights['delete']->isWrite() || $rights['delete']->module() !== $module
            ) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": objectRights["%s"] must be ["delete" => the write right of module %s that undoing its creation requires].', $tool->name, $class, $module));
            }
            $this->assertKnownRights('Tool', $tool->name, [$rights['delete']]);
        }
    }

    /**
     * tables name tables of the tool's module, without the prefix and in lower case, as PrestaShop
     * names its own. The module is the one of the tool's right. A table of PrestaShop (CoreTables) is
     * refused: its rows belong to objects an undo must go through. So is a table another module
     * declared: an undo of one module's tool would write the rows of another. The tool must be one
     * the history records, or the declaration would have no effect.
     *
     * @return string|null the module of the tool, null when it declares no table
     */
    private function assertValidTables(ToolDefinition $tool): ?string
    {
        if ([] === $tool->tables) {
            return null;
        }
        $module = $tool->capability instanceof ExtensionRight ? $tool->capability->module() : null;
        if (null === $module || !array_is_list($tool->tables)) {
            throw new \InvalidArgumentException(sprintf('Tool "%s": tables must list tables of the module of its right; the tool must require a right of a module.', $tool->name));
        }
        if (!UndoPolicy::records($tool)) {
            throw new \InvalidArgumentException(sprintf('Tool "%s": tables only make sense on a write tool the history records (not readOnly, not undoable: false; pass undoable: true for a tool bound to an orders right).', $tool->name));
        }
        foreach ($tool->tables as $table) {
            if (!is_string($table) || !TableRow::isTableName($table) || CoreTables::isCore($table)) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": tables only takes tables of its module, without the prefix and in lower case; "%s" is not one (tables of PrestaShop and of this module are refused).', $tool->name, is_scalar($table) ? (string) $table : gettype($table)));
            }
            if (isset($this->tables[$table]) && $this->tables[$table] !== $module) {
                throw new \InvalidArgumentException(sprintf('Tool "%s": table "%s" is already declared by module %s.', $tool->name, $table, $this->tables[$table]));
            }
        }

        return $module;
    }

    private function isObjectModelOf(string $class, string $module): bool
    {
        $modulesDir = $this->modulesDir ?? (defined('_PS_MODULE_DIR_') ? (string) constant('_PS_MODULE_DIR_') : null);
        if (null === $modulesDir || !class_exists($class) || !is_subclass_of($class, \ObjectModel::class)) {
            return false;
        }
        // A subclass of a core class (MyProduct extends Product) is a real product: every class between
        // it and ObjectModel must be the module's own too, or its right would delete core objects.
        foreach ([$class, ...array_values(class_parents($class) ?: [])] as $ancestor) {
            if (\ObjectModel::class === $ancestor) {
                return true;
            }
            if (!self::isDefinedIn($ancestor, $modulesDir, $module)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether a class is defined under the folder of a module. The name of a right is always in lower
     * case (RightCatalog), the folder keeps the case of the module name: they are compared in lower case.
     * The folder is resolved on its own, so that a module installed through a symbolic link
     * (modules/mymodule -> /src/mymodule) is read where its files really are.
     */
    private static function isDefinedIn(string $class, string $modulesDir, string $module): bool
    {
        $file = (new \ReflectionClass($class))->getFileName();
        $path = false === $file ? false : realpath($file);
        if (false === $path) {
            return false;
        }
        foreach (scandir($modulesDir) ?: [] as $entry) {
            if (strtolower($entry) !== $module) {
                continue;
            }
            $directory = realpath($modulesDir . DIRECTORY_SEPARATOR . $entry);
            if (false !== $directory && str_starts_with($path, $directory . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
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
