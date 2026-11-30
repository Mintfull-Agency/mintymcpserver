<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Admin;

use Mintfull\MintyMcpServer\Admin\LogRowPresenter;
use PHPUnit\Framework\TestCase;

final class LogRowPresenterTest extends TestCase
{
    public function testPresent_ShortArguments_ShownWholeWithoutDetails(): void
    {
        $row = LogRowPresenter::present(['date_add' => '2026-11-21 14:05:09', 'tool' => 'order_get', 'status' => 'ok', 'arguments' => '{"id_order":12}', 'message' => null, 'duration_ms' => '35']);

        self::assertSame('21/11/2026 14:05', $row['date']);
        self::assertSame('{"id_order":12}', $row['excerpt']);
        self::assertNull($row['arguments']);
        self::assertSame('', $row['message']);
        self::assertSame(35, $row['durationMs']);
    }

    public function testPresent_LongArguments_ExcerptAndIndentedJson(): void
    {
        $json = (string) json_encode(['name' => str_repeat('é', 150), 'ids' => [1, 2], 'options' => new \stdClass()], JSON_UNESCAPED_UNICODE);

        $row = LogRowPresenter::present(['arguments' => $json]);

        self::assertSame(LogRowPresenter::EXCERPT_LENGTH + 1, mb_strlen($row['excerpt']));
        self::assertStringEndsWith('…', $row['excerpt']);
        self::assertSame(['name' => str_repeat('é', 150), 'ids' => [1, 2], 'options' => []], json_decode((string) $row['arguments'], true));
        self::assertStringContainsString("\n    \"ids\"", (string) $row['arguments']);
        self::assertStringContainsString('"options": {}', (string) $row['arguments']);
    }

    public function testPresent_CutJson_KeptAsStored(): void
    {
        $stored = '{"description":"' . str_repeat('a', 200);

        self::assertSame($stored, LogRowPresenter::present(['arguments' => $stored])['arguments']);
    }

    public function testPresent_MissingColumns_EmptyValues(): void
    {
        $row = LogRowPresenter::present([]);

        self::assertNull($row['date']);
        self::assertSame(['', '', ''], [$row['tool'], $row['excerpt'], $row['employee']]);
    }
}
