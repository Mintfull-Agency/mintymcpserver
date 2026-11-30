<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\History;

use Mintfull\MintyMcpServer\History\ChangeStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChangeStoreCodecTest extends TestCase
{
    public function testEncode_Payload_ComesBackIdentical(): void
    {
        $payload = [
            'fields' => ['price' => ['before' => '19.90', 'after' => null]],
            'lang' => ['description' => [1 => ['before' => '<p>Pull « laine » 100 %</p>', 'after' => str_repeat('é', 5000)]]],
        ];

        $encoded = ChangeStore::encode($payload);

        self::assertMatchesRegularExpression('~^[A-Za-z0-9+/=]+$~', $encoded, 'Plain ASCII: safe through pSQL.');
        self::assertLessThan(strlen((string) json_encode($payload)), strlen($encoded), 'Repeated texts are compressed.');
        self::assertSame($payload, ChangeStore::decode($encoded));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDamagedPayloads(): iterable
    {
        yield 'empty (too large to be kept)' => [''];
        yield 'not base64' => ['%%%'];
        yield 'not compressed' => [base64_encode('{"a":1}')];
        yield 'not an object' => [base64_encode((string) gzcompress('"text"'))];
    }

    #[DataProvider('provideDamagedPayloads')]
    public function testDecode_DamagedPayload_IsNull(string $stored): void
    {
        self::assertNull(ChangeStore::decode($stored));
    }
}
