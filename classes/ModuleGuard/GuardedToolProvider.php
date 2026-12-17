<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ModuleGuard;

use Mintfull\MintyMcpServer\Mcp\PromptProviderInterface;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolOutput;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Puts the module guard in front of every tool of a provider that works on a third-party
 * module's data: writing tools are refused unless the module runs with its whole structure,
 * reading tools and dry runs only when its structure is missing; a version outside the tested
 * range adds a "warnings" entry to the answer. The tools the requirement exempts are left as
 * they are, and the tools themselves are unchanged.
 */
final class GuardedToolProvider implements ToolProviderInterface, PromptProviderInterface
{
    public function __construct(
        private readonly ToolProviderInterface $inner,
        private readonly ModuleRequirement $requirement,
        private readonly ModuleGuard $guard,
    ) {
    }

    public function getTools(): array
    {
        return array_map(
            fn (ToolDefinition $tool): ToolDefinition => in_array($tool->name, $this->requirement->exemptTools, true) ? $tool : $this->guarded($tool),
            $this->inner->getTools()
        );
    }

    public function getPrompts(): array
    {
        return $this->inner instanceof PromptProviderInterface ? $this->inner->getPrompts() : [];
    }

    /**
     * Adds the warnings to an answer, after those the tool gave itself.
     *
     * @param array<string, mixed>|ToolOutput $result
     * @param list<string> $warnings
     *
     * @return array<string, mixed>|ToolOutput
     */
    public static function withWarnings(array|ToolOutput $result, array $warnings): array|ToolOutput
    {
        if ([] === $warnings) {
            return $result;
        }
        if ($result instanceof ToolOutput) {
            return new ToolOutput(self::withWarnings($result->data, $warnings), $result->images);
        }
        $existing = $result['warnings'] ?? [];
        // A tool's own warnings are kept whatever their shape.
        $result['warnings'] = array_merge(is_array($existing) && array_is_list($existing) ? $existing : [$existing], $warnings);

        return $result;
    }

    /**
     * Whether this call may write: a writing tool, unless it runs as a dry run. When dry_run is
     * omitted, the default declared in the tool's schema applies (false when none is declared).
     */
    public static function writes(ToolDefinition $tool, Args $args): bool
    {
        if ($tool->readOnly) {
            return false;
        }
        if (!isset($tool->properties['dry_run']) || !is_array($tool->properties['dry_run'])) {
            return true;
        }
        $default = $tool->properties['dry_run']['default'] ?? false;

        return !$args->bool('dry_run', true === $default);
    }

    private function guarded(ToolDefinition $tool): ToolDefinition
    {
        $handler = $tool->handler;
        $requirement = $this->requirement;
        $guard = $this->guard;

        return $tool->withHandler(
            static function (Args $args, AuthContext $ctx) use ($tool, $handler, $requirement, $guard): array|ToolOutput {
                $warnings = self::writes($tool, $args)
                    ? $guard->beforeWrite($requirement, $ctx->idShop, $tool->name)
                    : $guard->beforeRead($requirement, $ctx->idShop, $tool->name);

                return self::withWarnings($handler($args, $ctx), $warnings);
            }
        );
    }
}
