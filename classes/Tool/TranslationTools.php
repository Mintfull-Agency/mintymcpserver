<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Translation\TranslationGuidelines;

/**
 * Translation guidelines of the shop. Always registered: they also serve the translation of
 * products, categories and CMS pages on shops without PrettyBlocks. They are read with shop_get_context.
 */
final class TranslationTools implements ToolProviderInterface
{
    public function __construct(
        private readonly TranslationGuidelines $guidelines,
        private readonly ModuleLogger $logger,
    ) {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new TranslationGuidelines(), $logger);
    }

    public function getTools(): array
    {
        $keep = ' Omit it to keep the current one, "" clears it.';

        return [
            new ToolDefinition(
                'translation_set_guidelines',
                'Set the translation guidelines',
                'Save the translation guidelines of this shop (also editable in the module settings page of the back office). '
                . 'Only when the user asks to record or change them. Each text you send replaces the previous one: read them first with '
                . 'shop_get_context and send the complete new version of the parts that change. '
                . sprintf('Each text is limited to %d characters; HTML tags are removed.', TranslationGuidelines::MAX_LENGTH),
                [
                    'style' => Schema::string('Tone, audience, market, spelling variant.' . $keep),
                    'glossary' => Schema::string('Imposed translations, one per line ("sérum = serum").' . $keep),
                    'do_not_translate' => Schema::string('Terms kept as they are, one per line (brand and range names).' . $keep),
                ],
                [],
                Capability::TRANSLATIONS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->setGuidelines(self::partial($args), $ctx),
                readOnly: false,
                destructive: true,
                idempotent: true
            ),
        ];
    }

    /**
     * Fields passed by the agent, null for the omitted ones.
     *
     * @return array<string, string|null>
     */
    public static function partial(Args $args): array
    {
        $partial = [];
        foreach (array_keys(TranslationGuidelines::FIELDS) as $field) {
            $partial[$field] = $args->string($field);
        }

        return $partial;
    }

    /**
     * @param array<string, string|null> $partial
     *
     * @return array<string, mixed>
     */
    private function setGuidelines(array $partial, AuthContext $ctx): array
    {
        $this->guidelines->set($ctx->idShop, $partial);
        $changed = array_keys(array_filter($partial, static fn (?string $value): bool => null !== $value));
        $this->logger->info('translation_set_guidelines: guidelines updated', [
            'tool' => 'translation_set_guidelines',
            'id_shop' => $ctx->idShop,
            'id_employee' => (int) $ctx->employee->id,
            'fields' => implode(',', $changed),
        ]);

        return ['guidelines' => $this->guidelines->get($ctx->idShop)];
    }
}
