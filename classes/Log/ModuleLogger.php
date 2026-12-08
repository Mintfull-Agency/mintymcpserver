<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Log;

/**
 * Logs where PrestaShop expects them:
 * - every level in a daily file of the kernel log directory, var/logs/mintymcpserver-YYYY-MM-DD.log
 *   (core FileLogger, next to the Symfony logs and other modules' files);
 * - warnings and errors also in the back-office log (Advanced Parameters > Logs, PrestaShopLogger),
 *   attributed to the employee and object concerned.
 */
class ModuleLogger
{
    private const FILE_PREFIX = 'mintymcpserver';
    private const OBJECT_TYPE = 'mintymcpserver';

    private ?\FileLogger $file = null;

    /**
     * @param array<string, scalar|null> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->toFile(\FileLogger::INFO, $message, $context);
    }

    /**
     * @param array<string, scalar|null> $context
     */
    public function warning(string $message, array $context = [], ?int $idEmployee = null): void
    {
        $this->toFile(\FileLogger::WARNING, $message, $context);
        $this->toBackOffice(2, $message, $context, $idEmployee);
    }

    /**
     * @param array<string, scalar|null> $context
     */
    public function error(string $message, array $context = [], ?int $idEmployee = null): void
    {
        $this->toFile(\FileLogger::ERROR, $message, $context);
        $this->toBackOffice(3, $message, $context, $idEmployee);
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function toFile(int $level, string $message, array $context): void
    {
        try {
            if (null === $this->file) {
                $directory = self::directory();
                if (!is_dir($directory) || !is_writable($directory)) {
                    throw new \RuntimeException($directory . ' is not writable');
                }
                $this->file = new \FileLogger(\FileLogger::INFO);
                $this->file->setFilename(sprintf('%s/%s-%s.log', $directory, self::FILE_PREFIX, date('Y-m-d')));
            }
            $this->file->log(self::format($message, $context), $level);
        } catch (\Throwable $e) {
            // Never let logging break the request, but never lose it either: PHP error log as last resort.
            error_log('mintymcpserver: file log failed (' . $e->getMessage() . '): ' . self::format($message, $context));
        }
    }

    /**
     * Deletes the daily files older than $days days. The date is read from the file name,
     * not from the file time, which a backup restore can change.
     */
    public static function purgeFiles(int $days, ?string $directory = null): void
    {
        self::deleteFiles(date('Y-m-d', strtotime(sprintf('-%d days', max(1, $days)))), $directory);
    }

    /**
     * Deletes every daily file of the module, on uninstall.
     */
    public static function purgeAllFiles(?string $directory = null): void
    {
        self::deleteFiles(null, $directory);
    }

    /**
     * @param string|null $before Y-m-d: files dated before it are deleted; null deletes them all
     */
    private static function deleteFiles(?string $before, ?string $directory): void
    {
        foreach (glob(($directory ?? self::directory()) . '/' . self::FILE_PREFIX . '-*.log') ?: [] as $path) {
            if (1 === preg_match('/-(\d{4}-\d{2}-\d{2})\.log$/', $path, $match)
                && (null === $before || $match[1] < $before)
                && !unlink($path)
            ) {
                error_log('mintymcpserver: could not delete the old log file ' . $path);
            }
        }
    }

    private static function directory(): string
    {
        return rtrim(_PS_ROOT_DIR_, '/') . '/var/logs';
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private function toBackOffice(int $severity, string $message, array $context, ?int $idEmployee): void
    {
        try {
            $objectId = isset($context['id_token']) ? (int) $context['id_token'] : null;
            \PrestaShopLogger::addLog(
                mb_substr('mintymcpserver: ' . self::format($message, $context), 0, 1000),
                $severity,
                null,
                self::OBJECT_TYPE,
                $objectId,
                true,
                $idEmployee
            );
        } catch (\Throwable $e) {
            error_log('mintymcpserver: back-office log failed (' . $e->getMessage() . '): ' . self::format($message, $context));
        }
    }

    /**
     * @param array<string, scalar|null> $context
     */
    private static function format(string $message, array $context): string
    {
        if ([] === $context) {
            return $message;
        }

        $pairs = [];
        foreach ($context as $key => $value) {
            $pairs[] = $key . '=' . (null === $value ? 'null' : str_replace(["\r", "\n"], ' ', (string) $value));
        }

        return $message . ' [' . implode(' ', $pairs) . ']';
    }
}
