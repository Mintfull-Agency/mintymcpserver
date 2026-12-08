<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\Capability;

/**
 * Which tool calls the history records.
 *
 * Every write tool by default, those of other modules included. Not recorded: orders, refunds and
 * payments (money and documents already sent cannot be taken back by rewriting rows), the cache
 * clear, the reverts themselves (recorded by ChangeReverter), and any tool declared undoable: false.
 * Stock is recorded as the quantity each line moved by, and undone by the opposite stock movement
 * (ChangeOperation::STOCK); module switches are reported by ModuleSwitcher (ChangeOperation::MODULE).
 * Carrier and shipping tools sit in the orders group but are declared undoable: true: a carrier
 * change is reported by CarrierEditor as one ChangeOperation::CARRIER record.
 */
final class UndoPolicy
{
    public const REVERT_TOOL = 'change_revert';
    /** Undoes several change sets, each recorded by ChangeReverter as its own undo. */
    public const BATCH_REVERT_TOOL = 'changes_revert_batch';

    public static function records(ToolDefinition $tool): bool
    {
        if ($tool->readOnly || self::REVERT_TOOL === $tool->name || self::BATCH_REVERT_TOOL === $tool->name || false === $tool->undoable) {
            return false;
        }
        if (true === $tool->undoable) {
            return true;
        }
        foreach ($tool->requiredCapabilities() as $right) {
            if ($right instanceof Capability && ('orders' === $right->group() || Capability::CACHE_CLEAR === $right)) {
                return false;
            }
        }

        return true;
    }
}
