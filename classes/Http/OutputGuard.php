<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Http;

use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Keeps the JSON answers of the module clean of what other code prints.
 *
 * A class file of another module with a blank line before "<?php" (PrettyBlocks 3.2.1 ships one),
 * a notice or a hook that echoes something would otherwise reach the client before the JSON
 * body: the AI client then reads an invalid answer and the headers can no longer be sent.
 */
final class OutputGuard
{
    /**
     * To call first in the controller init(), before PrestaShop or modules load anything.
     */
    public static function start(): void
    {
        ob_start();
    }

    /**
     * Drops every buffered output and logs what was dropped, so the culprit can be found.
     */
    public static function discard(?ModuleLogger $logger = null): void
    {
        $dropped = '';
        while (ob_get_level() > 0) {
            $dropped = (string) ob_get_clean() . $dropped;
        }
        if ('' === trim($dropped)) {
            return;
        }

        $excerpt = (string) preg_replace('~[^\P{C}\n]~u', '?', mb_substr(trim($dropped), 0, 160));
        ($logger ?? new ModuleLogger())->warning('Unexpected output from another component was dropped before an MCP/OAuth answer.', [
            'bytes' => strlen($dropped),
            'excerpt' => $excerpt,
        ]);
    }
}
