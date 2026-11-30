<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Cms;

use Mintfull\MintyMcpServer\Cms\LinkBlockContent;
use PHPUnit\Framework\TestCase;

final class LinkBlockContentTest extends TestCase
{
    public function testPages_CmsList_ReturnsPositiveIds(): void
    {
        self::assertSame([1, 4], LinkBlockContent::pages('{"cms":["1",false,"4"],"product":["7"]}'));
    }

    public function testPages_NoCmsList_ReturnsNothing(): void
    {
        self::assertSame([], LinkBlockContent::pages('{"product":["7"]}'));
        self::assertSame([], LinkBlockContent::pages('not json'));
    }

    public function testWithoutPage_LinkedPage_RemovesOnlyIt(): void
    {
        self::assertSame(
            '{"cms":["1","5"],"product":["4"],"static":["contact"]}',
            LinkBlockContent::withoutPage('{"cms":["1","4","5"],"product":["4"],"static":["contact"]}', 4)
        );
    }

    public function testWithoutPage_PageNotLinked_ReturnsNull(): void
    {
        self::assertNull(LinkBlockContent::withoutPage('{"cms":["1"],"product":["4"]}', 4));
    }
}
