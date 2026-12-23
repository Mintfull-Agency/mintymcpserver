<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * The "attachments" argument of catalog_attach_dropped_images, checked entry by entry
 * before anything is written: which photo goes on which product, as cover or not, with
 * which alternative texts and for which combinations.
 */
final class PhotoAttachments
{
    public const MAX_PER_CALL = 10;

    /**
     * @param callable(string): int $languageId language ISO code => id_lang; throws on an unknown or inactive one
     *
     * @return list<array{dropped_image_id: int, product_id: int, cover: bool, legends: array<int, string>, combination_ids: list<int>}>
     *
     * @throws InvalidArgumentsException
     */
    public static function parse(mixed $attachments, callable $languageId): array
    {
        if (!is_array($attachments) || [] === $attachments || count($attachments) > self::MAX_PER_CALL) {
            throw new InvalidArgumentsException(sprintf('Give 1 to %d photos per call.', self::MAX_PER_CALL));
        }

        $entries = [];
        $pairs = [];
        $covers = [];
        foreach (array_values($attachments) as $i => $entry) {
            $entry = is_array($entry) ? $entry : [];
            $idDropped = self::positiveInt($entry['dropped_image_id'] ?? null);
            $idProduct = self::positiveInt($entry['product_id'] ?? null);
            if (null === $idDropped || null === $idProduct) {
                throw new InvalidArgumentsException(sprintf('attachments[%d]: give a dropped_image_id and a product_id.', $i));
            }
            if (isset($pairs[$idDropped . '-' . $idProduct])) {
                throw new InvalidArgumentsException(sprintf('Photo %d is given twice for product %d.', $idDropped, $idProduct));
            }
            $pairs[$idDropped . '-' . $idProduct] = true;
            $cover = true === ($entry['cover'] ?? false);
            if ($cover) {
                if (isset($covers[$idProduct])) {
                    throw new InvalidArgumentsException(sprintf('Product %d: only one photo can be the cover.', $idProduct));
                }
                $covers[$idProduct] = true;
            }
            $entries[] = [
                'dropped_image_id' => $idDropped,
                'product_id' => $idProduct,
                'cover' => $cover,
                'legends' => self::legends($entry['legends'] ?? [], $i, $languageId),
                'combination_ids' => self::combinationIds($entry['combination_ids'] ?? [], $i),
            ];
        }

        return $entries;
    }

    /**
     * @return list<int>
     *
     * @throws InvalidArgumentsException
     */
    public static function combinationIds(mixed $ids, int $index): array
    {
        if (!is_array($ids)) {
            throw new InvalidArgumentsException(sprintf('attachments[%d].combination_ids takes a list of ids.', $index));
        }
        $combinationIds = [];
        foreach ($ids as $id) {
            if (!is_numeric($id) || (int) $id <= 0) {
                throw new InvalidArgumentsException(sprintf('attachments[%d].combination_ids takes positive ids.', $index));
            }
            $combinationIds[] = (int) $id;
        }

        return array_values(array_unique($combinationIds));
    }

    /**
     * @param callable(string): int $languageId
     *
     * @return array<int, string> text by language id
     *
     * @throws InvalidArgumentsException
     */
    public static function legends(mixed $legends, int $index, callable $languageId): array
    {
        if (!is_array($legends)) {
            throw new InvalidArgumentsException(sprintf('attachments[%d].legends takes a list of {language, text}.', $index));
        }
        $byLang = [];
        foreach ($legends as $legend) {
            $iso = is_array($legend) && is_string($legend['language'] ?? null) ? trim($legend['language']) : '';
            if ('' === $iso) {
                throw new InvalidArgumentsException(sprintf('attachments[%d].legends: give each text with its language ISO code (e.g. "fr").', $index));
            }
            $idLang = $languageId($iso);
            $text = is_string($legend['text'] ?? null) ? trim($legend['text']) : '';
            if (!self::isLegend($text)) {
                throw new InvalidArgumentsException(sprintf('attachments[%d]: the alternative text takes at most %d characters, without < > = { }.', $index, PhotoTargets::LEGEND_MAX_LENGTH));
            }
            $byLang[$idLang] = $text;
        }

        return $byLang;
    }

    /**
     * What an image legend accepts: its length, and the rule of Validate::isGenericName
     * (no < > = { }), written out so that it runs without the core. PrestaShop 9.1 and later accept
     * the equal sign; it is refused everywhere, so that a text valid on one shop is valid on another.
     */
    public static function isLegend(string $text): bool
    {
        return mb_strlen($text) <= PhotoTargets::LEGEND_MAX_LENGTH && 1 === preg_match('/^[^<>={}]*$/u', $text);
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }
}
