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
 * reading tools only when its structure is missing; a version outside the tested range adds
 * a "warnings" entry to the answer. The tools themselves are unchanged.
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
        return array_map(fn (ToolDefinition $tool): ToolDefinition => $this->guarded($tool), $this->inner->getTools());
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

    private function guarded(ToolDefinition $tool): ToolDefinition
    {
        $handler = $tool->handler;
        $requirement = $this->requirement;
        $guard = $this->guard;

        return $tool->withHandler(
            static function (Args $args, AuthContext $ctx) use ($tool, $handler, $requirement, $guard): array|ToolOutput {
                $warnings = $tool->readOnly
                    ? $guard->beforeRead($requirement, $ctx->idShop, $tool->name)
                    : $guard->beforeWrite($requirement, $ctx->idShop, $tool->name);

                return self::withWarnings($handler($args, $ctx), $warnings);
            }
        );
    }
}
