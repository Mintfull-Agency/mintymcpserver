<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Mcp\Confirmation;

/**
 * Why a write with dry_run=false was refused for lack of a valid confirmation_token.
 *
 * @api
 */
enum ConfirmationRefusal: string
{
    case MISSING = 'missing';
    case UNKNOWN = 'unknown';
    case EXPIRED = 'expired';
    case USED = 'used';
    case OTHER_TOOL = 'other_tool';
    case OTHER_ARGUMENTS = 'other_arguments';
    case OTHER_CONNECTION = 'other_connection';

    public function message(string $tool): string
    {
        $why = match ($this) {
            self::MISSING => 'no confirmation_token was given',
            self::UNKNOWN => 'the confirmation_token is unknown (mistyped, or expired and purged)',
            self::EXPIRED => sprintf('the confirmation_token has expired (it is valid %d minutes)', intdiv(WriteConfirmation::TTL_SECONDS, 60)),
            self::USED => 'the confirmation_token is spent: it is consumed as soon as a write is attempted with it, whether that write succeeded or not',
            self::OTHER_TOOL => 'the confirmation_token was issued by the dry run of another tool',
            self::OTHER_ARGUMENTS => 'the arguments differ from those of the dry run that issued the confirmation_token',
            self::OTHER_CONNECTION => 'the confirmation_token was issued to another connection, employee or shop',
        };

        if (self::USED === $this) {
            // The earlier write that spent the token may have changed the shop, even if its answer was lost.
            return sprintf('"%s" with dry_run=false was refused: %s. This call changed nothing, but the earlier write made with this token may have: check the current state before retrying.', $tool, $why);
        }

        return sprintf('"%s" with dry_run=false was refused: %s. Nothing was changed.', $tool, $why);
    }

    public function hint(string $tool): string
    {
        if (self::USED === $this) {
            return sprintf(
                'A retry needs a new simulation: run "%1$s" again with dry_run=true and the exact arguments of the write (it also shows whether the earlier write went through), then call "%1$s" with dry_run=false and the new confirmation_token (single use, valid %2$d minutes).',
                $tool,
                intdiv(WriteConfirmation::TTL_SECONDS, 60)
            );
        }

        return sprintf(
            'Run "%1$s" again with dry_run=true and the exact arguments of the write, show the result to the user, then once they confirm call "%1$s" with the same arguments, dry_run=false and the confirmation_token of that answer (single use, valid %2$d minutes).',
            $tool,
            intdiv(WriteConfirmation::TTL_SECONDS, 60)
        );
    }
}
