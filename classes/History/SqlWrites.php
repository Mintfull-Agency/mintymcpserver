<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * How an extension tool reports the writes it makes by SQL, which run no hook, so that the history
 * records them and change_revert can undo them.
 *
 * - A row of a table of the module, declared on the tool (ToolDefinition::$tables): rowWillChange()
 *   before an UPDATE or a DELETE of that row, rowInserted() after an INSERT, with the key it got.
 *   Rows only, by their full primary key: a write by a WHERE clause on other columns reports each
 *   row it touches, read first. An UPDATE that changes the primary key reports both keys before
 *   the write: the row under its old key is then recorded as deleted, under its new key as inserted
 *   (rowWillChange() with the new key, before the write, is what makes the undo delete it).
 * - An ObjectModel whose tables (main, _lang, _shop) the tool writes by SQL: objectWillChange()
 *   before the write. The undo then goes through the ObjectModel, as for any update.
 *
 * Outside a call the history records (another code path of the module, a tool declared
 * undoable: false), every method does nothing. A report the history cannot take (a table the tool
 * did not declare, a key that is not the primary key, a table that does not exist) never stops the
 * write: it is logged, and the call stays listed in the history but cannot be undone, as it would be
 * undone partially. Same for a row holding a binary value (BLOB, BINARY), or a table whose primary
 * key has a column named like a credential (token, key...): the history keeps text only, and never a
 * credential.
 *
 * Reports made by a hook of the module during the call of another tool (a product_update that runs
 * hookActionProductUpdate) are ignored when another extension tool declared the table: as every write
 * of a hook, the undo of that call does not put them back.
 *
 * @api
 */
final class SqlWrites
{
    /**
     * Before an UPDATE or a DELETE of one row of a declared table.
     *
     * @param array<string, int|string> $key the primary key of the row, [column => value], every column of it
     */
    public static function rowWillChange(string $table, array $key): void
    {
        self::report(__FUNCTION__, $table, static function (ChangeRecording $recording) use ($table, $key): void {
            $recording->rowWillChange($table, $key);
        });
    }

    /**
     * After an INSERT of one row in a declared table, with the key it got (Db::Insert_ID() for an
     * auto-increment key). Only for a row that did not exist before: the undo deletes it.
     *
     * @param array<string, int|string> $key
     */
    public static function rowInserted(string $table, array $key): void
    {
        self::report(__FUNCTION__, $table, static function (ChangeRecording $recording) use ($table, $key): void {
            $recording->rowInserted($table, $key);
        });
    }

    /**
     * Before a SQL write to the tables of an ObjectModel (a class of the module or of the core).
     *
     * @param class-string $class as get_class() gives it
     */
    public static function objectWillChange(string $class, int $id): void
    {
        $recording = ChangeCapture::active();
        if (null === $recording) {
            return;
        }
        try {
            if ($id <= 0 || !class_exists($class) || !is_subclass_of($class, \ObjectModel::class)) {
                throw new \InvalidArgumentException(sprintf('SqlWrites::objectWillChange() takes an ObjectModel class and the id of an object; got %s %d.', $class, $id));
            }
            if (!$recording->objectIdWillChange($class, $id)) {
                throw new \InvalidArgumentException(sprintf('SqlWrites::objectWillChange(): %s %d does not exist or is not followed by the history.', $class, $id));
            }
        } catch (\Throwable $e) {
            self::refuse($recording, $e);
        }
    }

    /**
     * @param \Closure(ChangeRecording): void $report
     */
    private static function report(string $method, string $table, \Closure $report): void
    {
        $recording = ChangeCapture::active();
        if (null === $recording) {
            return;
        }
        try {
            if ($recording->ignoresTable($table)) {
                // A hook of a module whose tool declared the table, run during another tool's call.
                return;
            }
            if (!$recording->writesTable($table)) {
                throw new \InvalidArgumentException(sprintf('SqlWrites::%s(): tool "%s" did not declare table "%s" in ToolDefinition::$tables.', $method, $recording->tool, $table));
            }
            $report($recording);
        } catch (\Throwable $e) {
            self::refuse($recording, $e);
        }
    }

    /**
     * The write goes on: the call is listed, never undone (it would be undone partially).
     */
    private static function refuse(ChangeRecording $recording, \Throwable $e): void
    {
        $recording->markIncomplete();
        try {
            (new ModuleLogger())->error('History: a SQL write of the tool call could not be recorded, the call cannot be undone: ' . $e->getMessage(), [
                'tool' => $recording->tool,
                'id_shop' => $recording->idShop,
            ]);
        } catch (\Throwable) {
            // The log is a convenience: the call is already marked as not undoable.
        }
    }
}
