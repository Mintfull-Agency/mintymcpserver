<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Security\AuthContext;

/**
 * Records what each write tool call changes, around the call (McpServer::runTool).
 *
 * The history must never break a tool call: every failure here is logged, and the call goes on
 * as it would without history.
 */
class ChangeJournal
{
    public function __construct(
        private readonly ChangeStore $store,
        private readonly ShopObjects $shop,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * @return ChangeRecording|null null when this call is not recorded
     */
    public function start(ToolDefinition $tool, AuthContext $context): ?ChangeRecording
    {
        if (!UndoPolicy::records($tool)) {
            return null;
        }
        $recording = new ChangeRecording($tool->name, $context->idShop, $context->idLang, $this->shop, $tool->tables);

        return ChangeCapture::begin($recording) ? $recording : null;
    }

    /**
     * Ends the recording and stores what changed.
     *
     * @return int|null id of the change set, null when nothing was changed or recorded
     */
    public function finish(?ChangeRecording $recording, AuthContext $context, bool $succeeded): ?int
    {
        if (null === $recording) {
            return null;
        }
        ChangeCapture::end($recording);

        try {
            // Records first: reading the state after the call may find what makes the set incomplete.
            $records = $recording->records();
            $note = $recording->note();

            return $this->store->save(
                $context->idShop,
                (int) $context->employee->id,
                $context->token->id,
                $recording->tool,
                $succeeded ? ChangeSet::STATUS_DONE : ChangeSet::STATUS_FAILED,
                $records,
                $note,
                // A call whose writes could not be recorded is listed even with nothing recorded.
                keepEmpty: ChangeSet::NOTE_INCOMPLETE === $note,
            );
        } catch (\Throwable $e) {
            $this->logger->error('History: the changes of a tool call could not be recorded: ' . $e->getMessage(), [
                'tool' => $recording->tool,
                'id_shop' => $context->idShop,
                'id_token' => $context->token->id,
            ], (int) $context->employee->id);

            return null;
        }
    }

    /**
     * Runs $batch, several recorded calls, without dropping the older versions of the objects
     * they change (ChangeStore::keepAllVersions()).
     *
     * @template T
     *
     * @param \Closure(): T $batch
     *
     * @return T
     */
    public function keepingAllVersions(\Closure $batch): mixed
    {
        $this->store->keepAllVersions(true);
        try {
            return $batch();
        } finally {
            $this->store->keepAllVersions(false);
        }
    }

    /** Answer of undoBlocker() when the saved set could not be read back. */
    public const BLOCKER_UNKNOWN = 'unknown';

    /**
     * Why a change set just saved cannot be undone, or null when change_revert can undo it: what
     * the recording noted (too many objects, incomplete, several shops) and what the store added
     * when saving (too large, deletion), read back from the stored set.
     */
    public function undoBlocker(int $idShop, int $idSet): ?string
    {
        try {
            $set = $this->store->findOutline($idShop, $idSet);
        } catch (\Throwable $e) {
            $this->logger->error('History: change set ' . $idSet . ' could not be read back: ' . $e->getMessage(), ['id_shop' => $idShop]);

            return self::BLOCKER_UNKNOWN;
        }
        if (null === $set) {
            return self::BLOCKER_UNKNOWN;
        }

        return $set->isUndoable() ? null : ($set->blocker() ?? self::BLOCKER_UNKNOWN);
    }

    public function linkLog(?int $idSet, ?int $idLog): void
    {
        if (null === $idSet || null === $idLog || $idLog <= 0) {
            return;
        }
        try {
            $this->store->linkLog($idSet, $idLog);
        } catch (\Throwable $e) {
            $this->logger->error('History: change set ' . $idSet . ' could not be linked to the audit log: ' . $e->getMessage());
        }
    }
}
