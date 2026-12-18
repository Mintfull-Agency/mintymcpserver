<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolRegistry;
use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * Who may see and undo a change set: its author or a super administrator, and only with every
 * right of the tool that made the change. Undoing never gives more power than the original write.
 */
final class HistoryAccess
{
    public const DENIED_NOT_YOURS = 'not_yours';
    public const DENIED_UNKNOWN_TOOL = 'unknown_tool';
    public const DENIED_MISSING_RIGHT = 'missing_right';
    /** Undoing would create or delete an object no tool right covers (ObjectRights). */
    public const DENIED_UNCOVERED_OBJECT = 'uncovered_object';

    /** Reverts of reverts are followed this far back to find the tool of the original change. */
    private const MAX_CHAIN = 20;

    public function __construct(
        private readonly ChangeStore $store,
        private readonly ToolRegistry $registry,
    ) {
    }

    /**
     * The tool whose rights govern this change set: for a revert, the tool of the change it undid.
     */
    public function rootTool(ChangeSet $set): ?ToolDefinition
    {
        $tool = $set->tool;
        $parent = $set->revertsId;
        // Followed on the set rows only (no payload decoded): a long chain of undos stays cheap.
        for ($depth = 0; UndoPolicy::REVERT_TOOL === $tool && $depth < self::MAX_CHAIN; ++$depth) {
            if (null === $parent) {
                return null;
            }
            $row = $this->store->parentOf($set->idShop, $parent);
            if (null === $row) {
                return null;
            }
            $tool = $row['tool'];
            $parent = $row['reverts'];
        }

        return UndoPolicy::REVERT_TOOL === $tool ? null : $this->registry->get($tool);
    }

    /**
     * @param \Closure(RightInterface): bool $can whether the caller holds a right
     * @param bool $superAdminDecidesUnknown true in the back office only: there a super administrator
     *                                       acts with all their rights. Through MCP their connection may hold
     *                                       fewer rights, which an unknown tool cannot be checked against.
     *
     * @return array{reason: string, right: string|null}|null null when allowed
     */
    public function denial(ChangeSet $set, \Employee $employee, \Closure $can, bool $superAdminDecidesUnknown = false): ?array
    {
        if ($set->idEmployee !== (int) $employee->id && !$employee->isSuperAdmin()) {
            return ['reason' => self::DENIED_NOT_YOURS, 'right' => null];
        }
        $tool = $this->rootTool($set);
        if (null === $tool) {
            // Module removed, or the original change purged: only a super administrator, in the back office.
            return $superAdminDecidesUnknown && $employee->isSuperAdmin() ? null : ['reason' => self::DENIED_UNKNOWN_TOOL, 'right' => null];
        }
        foreach ($tool->requiredCapabilities() as $right) {
            if (!$can($right)) {
                return ['reason' => self::DENIED_MISSING_RIGHT, 'right' => $right->id()];
            }
        }
        // Undoing a creation deletes, undoing a deletion creates: the right of that act too, as if
        // the caller ran the delete or create tool (the original tool may only hold the other one).
        // For an object of a module, the right its tool declared (ToolDefinition::$objectRights).
        foreach ($set->records as $record) {
            $right = ObjectRights::extraRightFor($record, $tool);
            if (false === $right) {
                if (!($superAdminDecidesUnknown && $employee->isSuperAdmin())) {
                    return ['reason' => self::DENIED_UNCOVERED_OBJECT, 'right' => $record->objectType];
                }
                continue;
            }
            if (null !== $right && !$can($right)) {
                return ['reason' => self::DENIED_MISSING_RIGHT, 'right' => $right->id()];
            }
        }

        return null;
    }

    /**
     * Values are shown only for tools whose arguments the audit log keeps: personal data and
     * secrets stay out of the history screens (they are still put back by a revert).
     */
    public function showsValues(ChangeSet $set): bool
    {
        $tool = $this->rootTool($set);

        return null !== $tool && $tool->logArguments;
    }
}
