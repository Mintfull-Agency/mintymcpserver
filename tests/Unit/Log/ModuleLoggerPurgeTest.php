<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Log;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use PHPUnit\Framework\TestCase;

final class ModuleLoggerPurgeTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mintymcpserver-logs-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        foreach ([date('Y-m-d'), date('Y-m-d', strtotime('-5 days')), date('Y-m-d', strtotime('-40 days'))] as $day) {
            touch(sprintf('%s/mintymcpserver-%s.log', $this->directory, $day));
        }
        touch($this->directory . '/other-module-2001-01-01.log');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testDeletesOnlyTheModuleFilesPastTheRetention(): void
    {
        ModuleLogger::purgeFiles(30, $this->directory);

        self::assertSame([
            'mintymcpserver-' . date('Y-m-d', strtotime('-5 days')) . '.log',
            'mintymcpserver-' . date('Y-m-d') . '.log',
            'other-module-2001-01-01.log',
        ], $this->files());
    }

    public function testDeletesEveryModuleFileOnUninstall(): void
    {
        ModuleLogger::purgeFiles(null, $this->directory);

        self::assertSame(['other-module-2001-01-01.log'], $this->files());
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_map('basename', glob($this->directory . '/*') ?: []);
    }
}
