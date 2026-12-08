<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Extension\Attribute;

use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Logs each error about the attribute tools once per module version. The tools are read again on
 * every request (the OAuth metadata endpoints included): a skipped tool would otherwise fill the
 * log file and ps_log. Upgrading the module or clearing the cache logs the errors again.
 *
 * @internal
 */
final class OnceLog
{
    /** Entries kept: enough for every module of a shop, small enough to read on each request. */
    private const MAX_ENTRIES = 500;

    /** @var array<string, true>|null hashes of the errors already logged */
    private ?array $logged = null;

    public function __construct(
        private readonly ModuleLogger $logger,
        private readonly CacheFile $file = new CacheFile(null),
    ) {
    }

    /**
     * @param string $scope what the error depends on, typically "<module>@<version>"
     * @param array<string, mixed> $context
     */
    public function error(string $scope, string $message, array $context = []): void
    {
        if (null === $this->logged) {
            $this->logged = [];
            foreach ($this->file->read() as $hash) {
                if (is_string($hash)) {
                    $this->logged[$hash] = true;
                }
            }
        }
        $hash = sha1($scope . "\0" . $message);
        if (isset($this->logged[$hash])) {
            return;
        }

        $this->logger->error($message, $context);
        $this->logged[$hash] = true;
        if (count($this->logged) > self::MAX_ENTRIES) {
            $this->logged = array_slice($this->logged, -self::MAX_ENTRIES, null, true);
        }
        // Not written: the error is logged again on the next request, as before.
        $this->file->write(array_keys($this->logged));
    }
}
