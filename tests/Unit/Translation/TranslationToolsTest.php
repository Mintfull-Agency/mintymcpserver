<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Translation;

use Mintfull\MintyMcpServer\Dto\Token;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\AccessReport;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Tool\TranslationTools;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;
use PHPUnit\Framework\TestCase;

final class TranslationToolsTest extends TestCase
{
    public function testTools_OnlySetGuidelines_NeedsContentUpdate(): void
    {
        $tools = (new TranslationTools($this->createStub(TranslationGuidelines::class), $this->createStub(ModuleLogger::class)))->getTools();

        self::assertCount(1, $tools);
        self::assertSame('translation_set_guidelines', $tools[0]->name);
        self::assertSame(Capability::TRANSLATIONS_UPDATE, $tools[0]->capability);
        self::assertFalse($tools[0]->readOnly);
        self::assertTrue($tools[0]->destructive);
        self::assertStringContainsString('shop_get_context', $tools[0]->description);
        self::assertSame(['style', 'glossary', 'do_not_translate'], array_keys($tools[0]->properties));
    }

    public function testPartial_OmittedFieldsAreNullAndEmptyStringClears(): void
    {
        self::assertSame(
            ['style' => null, 'glossary' => '', 'do_not_translate' => 'Acme'],
            TranslationTools::partial(new Args(['glossary' => '', 'do_not_translate' => 'Acme']))
        );
    }

    public function testSetGuidelines_WritesTheConnectionShopAndReturnsTheResult(): void
    {
        $guidelines = $this->createMock(TranslationGuidelines::class);
        $guidelines->expects(self::once())
            ->method('set')
            ->with(3, ['style' => 'Warm.', 'glossary' => null, 'do_not_translate' => null]);
        $guidelines->method('get')->with(3)->willReturn(['style' => 'Warm.', 'glossary' => '', 'do_not_translate' => '']);

        $tool = (new TranslationTools($guidelines, $this->createStub(ModuleLogger::class)))->getTools()[0];
        $result = ($tool->handler)(new Args(['style' => 'Warm.']), $this->context(3));

        self::assertSame(['guidelines' => ['style' => 'Warm.', 'glossary' => '', 'do_not_translate' => '']], $result);
    }

    private function context(int $idShop): AuthContext
    {
        $capabilities = [Capability::TRANSLATIONS_UPDATE];

        return new AuthContext(
            new Token(1, 1, $idShop, 'test', 'mcp_test', $capabilities, [], null, null, null, null, new \DateTimeImmutable()),
            new \Employee(),
            $idShop,
            1,
            new AccessReport($capabilities, []),
            '127.0.0.1'
        );
    }
}
