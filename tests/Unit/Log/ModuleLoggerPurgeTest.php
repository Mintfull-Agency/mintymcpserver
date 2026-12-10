<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Log;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

final class ModuleLoggerPurgeTest extends TestCase
{
    private string $directory;
    /** @var array{today: string, recent: string, old: string} file names, dated once */
    private array $files;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mintymcpserver-logs-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        $now = time();
        $this->files = [
            'today' => 'mintymcpserver-' . date('Y-m-d', $now) . '.log',
            'recent' => 'mintymcpserver-' . date('Y-m-d', strtotime('-5 days', $now)) . '.log',
            'old' => 'mintymcpserver-' . date('Y-m-d', strtotime('-40 days', $now)) . '.log',
        ];
        foreach ([...array_values($this->files), 'other-module-2001-01-01.log'] as $name) {
            touch($this->directory . '/' . $name);
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testDeletesOnlyTheModuleFilesPastTheRetention(): void
    {
        ModuleLogger::purgeFiles(30, $this->directory);

        $expected = [$this->files['today'], $this->files['recent'], 'other-module-2001-01-01.log'];
        sort($expected);
        self::assertSame($expected, $this->remaining());
    }

    public function testDeletesEveryModuleFileOnUninstall(): void
    {
        ModuleLogger::purgeAllFiles($this->directory);

        self::assertSame(['other-module-2001-01-01.log'], $this->remaining());
    }

    /**
     * @return list<string>
     */
    private function remaining(): array
    {
        $names = array_map('basename', glob($this->directory . '/*') ?: []);
        sort($names);

        return $names;
    }
}
