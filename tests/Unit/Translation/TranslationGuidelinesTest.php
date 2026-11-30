<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Translation;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TranslationGuidelinesTest extends TestCase
{
    public function testNormalise_PartialUpdate_KeepsOmittedAndNullFieldsOut(): void
    {
        $clean = TranslationGuidelines::normalise(['style' => '  <b>Warm</b> tone ', 'glossary' => null]);

        self::assertSame(['style' => 'Warm tone'], $clean);
    }

    public function testNormalise_EmptyString_ClearsTheField(): void
    {
        self::assertSame(['do_not_translate' => ''], TranslationGuidelines::normalise(['do_not_translate' => '   ']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideInvalidPartials(): iterable
    {
        yield 'unknown field' => [['tone' => 'Warm']];
        yield 'not a text' => [['glossary' => ['a = b']]];
        yield 'too long after cleaning' => [['style' => str_repeat('a', TranslationGuidelines::MAX_LENGTH + 1)]];
    }

    /**
     * @param array<string, mixed> $partial
     */
    #[DataProvider('provideInvalidPartials')]
    public function testNormalise_InvalidPartial_Throws(array $partial): void
    {
        $this->expectException(InvalidArgumentsException::class);

        TranslationGuidelines::normalise($partial);
    }

    public function testNormalise_TagsDoNotCountInTheLength_Passes(): void
    {
        $text = '<p>' . str_repeat('a', TranslationGuidelines::MAX_LENGTH) . '</p>';

        self::assertSame(TranslationGuidelines::MAX_LENGTH, mb_strlen(TranslationGuidelines::normalise(['style' => $text])['style']));
    }

    public function testToPromptText_WithTexts_ListsTheWrittenOnesInOrder(): void
    {
        $text = TranslationGuidelines::toPromptText(['style' => 'Warm.', 'glossary' => '', 'do_not_translate' => 'Acme']);

        self::assertSame("Style:\nWarm.\n\nNever translate:\nAcme", $text);
    }

    public function testToPromptText_Empty_ReturnsTheFallback(): void
    {
        self::assertSame(
            TranslationGuidelines::EMPTY_PROMPT_TEXT,
            TranslationGuidelines::toPromptText(['style' => '', 'glossary' => '', 'do_not_translate' => ''])
        );
        self::assertSame('none', TranslationGuidelines::toPromptText(['style' => '', 'glossary' => '', 'do_not_translate' => ''], 'none'));
    }

    public function testConfigurationKeys_UseTheModulePrefix(): void
    {
        foreach (TranslationGuidelines::configurationKeys() as $key) {
            self::assertStringStartsWith('MINTYMCPSERVER_TRANSLATION_', $key);
        }
        self::assertCount(3, TranslationGuidelines::configurationKeys());
    }
}
