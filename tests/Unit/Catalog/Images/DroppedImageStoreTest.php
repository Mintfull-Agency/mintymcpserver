<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog\Images;

use Mintfull\MintyMcpServer\Catalog\Images\DroppedImageStore;
use Mintfull\MintyMcpServer\Catalog\Images\ImageFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DroppedImageStoreTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'file alone' => ['face.jpg', 'face.jpg'];
        yield 'folder kept' => ['MINISAC26/face.jpg', 'MINISAC26/face.jpg'];
        yield 'windows separators' => ['Shoot\\MINISAC26\\face.jpg', 'Shoot/MINISAC26/face.jpg'];
        yield 'no way up' => ['../../etc/passwd', 'etc/passwd'];
        yield 'empty segments and spaces' => ['/ Shoot //./face.jpg ', 'Shoot/face.jpg'];
    }

    #[DataProvider('names')]
    public function testRelativeName_DroppedName_KeepsOnlyTheFolders(string $name, string $expected): void
    {
        self::assertSame($expected, DroppedImageStore::relativeName($name));
    }

    public function testIsDroppedAgain_SamePictureSameName_IsRefused(): void
    {
        self::assertTrue(DroppedImageStore::isDroppedAgain(self::picture(), 'EGM007N/EGM007N-3.png', self::pending()));
    }

    public function testIsDroppedAgain_SamePictureInAnotherProductFolder_IsKept(): void
    {
        self::assertFalse(DroppedImageStore::isDroppedAgain(self::picture(), 'EGM030N/EGM030N-3.png', self::pending()));
    }

    public function testIsDroppedAgain_AnotherPictureSameName_IsKept(): void
    {
        $other = ImageFingerprint::fromString('ffffffffffffffff:ffffff:' . str_repeat('000000ff', 16));

        self::assertFalse(DroppedImageStore::isDroppedAgain($other, 'EGM007N/EGM007N-3.png', self::pending()));
    }

    public function testAttachmentsOf_EntriesWithoutDone_AreFinished(): void
    {
        self::assertSame(
            [['product_id' => 5, 'image_id' => 50, 'done' => true], ['product_id' => 6, 'image_id' => 60, 'done' => false]],
            DroppedImageStore::attachmentsOf(['attachments' => '[{"product_id":5,"image_id":50},{"product_id":6,"image_id":60,"done":false},"junk"]'])
        );
    }

    public function testUnfinishedImage_JournaledThenFinished_IsGoneOnceDone(): void
    {
        $journal = DroppedImageStore::withAttachment([], 5, 50, false);
        self::assertSame(50, DroppedImageStore::unfinishedImage(['attachments' => (string) json_encode($journal)], 5));
        self::assertNull(DroppedImageStore::unfinishedImage(['attachments' => (string) json_encode($journal)], 6));

        $journal = DroppedImageStore::withAttachment($journal, 5, 50, true);
        self::assertSame([['product_id' => 5, 'image_id' => 50, 'done' => true]], $journal);
        self::assertNull(DroppedImageStore::unfinishedImage(['attachments' => (string) json_encode($journal)], 5));
    }

    public function testWithAttachment_FinishedEntry_StaysFinished(): void
    {
        $journal = DroppedImageStore::withAttachment([['product_id' => 5, 'image_id' => 50, 'done' => true]], 5, 50, false);

        self::assertTrue($journal[0]['done']);
    }

    private static function picture(): ImageFingerprint
    {
        return ImageFingerprint::fromString('00001c1c0f1f1f1f:ffffff:' . str_repeat('c8142880', 2) . str_repeat('ffffff00', 14));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function pending(): array
    {
        return [['original_name' => 'EGM007N/EGM007N-3.png', 'fingerprint' => self::picture()->toString()]];
    }
}
