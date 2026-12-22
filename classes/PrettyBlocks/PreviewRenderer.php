<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

/**
 * Renders a draft zone of pb_preview the way PrettyBlocks renders a zone on the front office.
 *
 * It follows PrettyBlocks::renderZone() (checked on 3.2.x): one PrettyBlocksModel per block, merged
 * with the fields of its type, presented by BlockPresenter, then the module template zone.tpl. The
 * models are built in memory and never saved. The PrettyBlocks classes are reached by name: they
 * are not part of this module, and a version that renames them is reported, not crashed into.
 */
class PreviewRenderer
{
    private const MODEL_CLASS = 'PrettyBlocksModel';
    private const PRESENTER_CLASS = 'BlockPresenter';
    private const ZONE_TEMPLATE = 'module:prettyblocks/views/templates/front/zone.tpl';

    /**
     * Whether the installed PrettyBlocks offers what the preview relies on. Call it on the front office,
     * once the module is loaded.
     */
    public static function isSupported(): bool
    {
        return self::offers(self::MODEL_CLASS, 'mergeStateWithFields') && self::offers(self::PRESENTER_CLASS, 'present');
    }

    private static function offers(string $class, string $method): bool
    {
        return class_exists($class) && method_exists($class, $method);
    }

    public function __construct(private readonly NativeContent $nativeContent = new NativeContent())
    {
    }

    /**
     * @param list<array<string, mixed>> $blocks the draft blocks, in display order
     */
    public function render(\Module $prettyBlocks, \Context $context, string $zone, array $blocks, int $idLang, int $idShop): string
    {
        $presented = [];
        foreach ($blocks as $position => $block) {
            $model = self::instantiate(self::MODEL_CLASS);
            $idBlock = (int) ($block['id_prettyblocks'] ?? 0);
            $values = [
                'id' => $idBlock,
                'id_prettyblocks' => $idBlock,
                'instance_id' => (string) ($block['instance_id'] ?? ''),
                'code' => (string) ($block['code'] ?? ''),
                'name' => (string) ($block['name'] ?? ''),
                'template' => (string) ($block['template'] ?? ''),
                'default_params' => (string) ($block['default_params'] ?? ''),
                'config' => (string) ($block['config'] ?? ''),
                // Never an empty string: PrettyBlocks iterates the decoded value unguarded.
                'state' => '' === (string) ($block['state'] ?? '') ? '[]' : (string) $block['state'],
                'zone_name' => $zone,
                'position' => $position + 1,
                'id_shop' => $idShop,
                'id_lang' => $idLang,
            ];
            foreach ($values as $property => $value) {
                $model->{$property} = $value;
            }
            $merged = call_user_func([$model, 'mergeStateWithFields'], $idLang);
            $presented[] = self::withoutAjax((array) call_user_func([self::instantiate(self::PRESENTER_CLASS), 'present'], $merged));
        }

        // Only while the zone is rendered: the theme must not take the preview for a product page.
        $native = $this->nativeContent->variables($zone, $idLang, $idShop);
        $context->smarty->assign($native + [
            'zone_name' => $zone,
            'priority' => false,
            'alias' => '',
            'blocks' => $presented,
        ]);

        try {
            return (string) $prettyBlocks->fetch(self::ZONE_TEMPLATE);
        } finally {
            if ([] !== $native) {
                $context->smarty->clearAssign(array_keys($native));
            }
        }
    }

    /**
     * zone.tpl prints a loading message instead of a block loaded in AJAX, which PrettyBlocks then reads from
     * the database: the draft is not there.
     *
     * @param array<string, mixed> $block
     *
     * @return array<string, mixed>
     */
    public static function withoutAjax(array $block): array
    {
        if (isset($block['settings']['default']['load_ajax'])) {
            $block['settings']['default']['load_ajax'] = false;
        }

        return $block;
    }

    /**
     * A class of PrettyBlocks, created by name: this module does not depend on it.
     */
    private static function instantiate(string $class): object
    {
        if (!class_exists($class)) {
            throw new \RuntimeException(sprintf('PrettyBlocks class %s is missing.', $class));
        }

        return new $class();
    }
}
