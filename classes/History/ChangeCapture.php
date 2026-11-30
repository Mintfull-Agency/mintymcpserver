<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

/**
 * The recording of the tool call running in this PHP request, if any.
 *
 * PrestaShop calls the module hooks on its own module instance, not on the objects of the MCP
 * request: this holder is the bridge between the two. It is a static on purpose, scoped to one
 * call (begin ... end), and empty the rest of the time, so the hooks cost nothing outside a call.
 */
final class ChangeCapture
{
    private static ?ChangeRecording $active = null;

    /**
     * @return bool false when another recording is already running (it keeps the writes)
     */
    public static function begin(ChangeRecording $recording): bool
    {
        if (null !== self::$active) {
            return false;
        }
        self::$active = $recording;

        return true;
    }

    public static function active(): ?ChangeRecording
    {
        return self::$active;
    }

    public static function end(ChangeRecording $recording): void
    {
        if (self::$active === $recording) {
            self::$active = null;
        }
    }
}
