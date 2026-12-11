<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Support;

/**
 * Wording shared by the tools that answer a preview before writing (dry_run).
 *
 * Irreversible tools (deletes, order cancellation) run as a dry run unless dry_run=false is
 * passed: an agent acting on a chat sentence first shows the user what would happen. The answer of
 * a dry run carries a confirmation_token, which the call with dry_run=false must bring back with the
 * same arguments (McpServer, Mcp\Confirmation\WriteConfirmation).
 */
final class DryRun
{
    public const IRREVERSIBLE = 'Show this to the user and call again with the same arguments, dry_run=false and the confirmation_token of this answer once they confirm: it cannot be undone.';

    public const CONFIRM = 'Show this to the user and call again with the same arguments, dry_run=false and the confirmation_token of this answer once they confirm.';

    public const USUALLY_REVERTIBLE = 'Show this to the user and call again with the same arguments, dry_run=false and the confirmation_token of this answer once they confirm (change_revert can usually put it back).';

    public const SCHEMA_DEFAULT_TRUE = 'true (default): check and show what would happen, nothing is written. false: do it.';

    public const SCHEMA_DEFAULT_FALSE = 'true: check and show what would happen, nothing is written (default false).';

    private function __construct()
    {
    }
}
