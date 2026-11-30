<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Cms;

/**
 * The "content" column of a ps_linklist block: a JSON object such as
 * {"cms": ["1", "4"], "product": [...], "static": [...], "category": [...]}.
 */
final class LinkBlockContent
{
    /**
     * Pages linked by the block.
     *
     * @return list<int>
     */
    public static function pages(string $json): array
    {
        $content = json_decode($json, true);

        return is_array($content) && is_array($content['cms'] ?? null)
            ? array_values(array_filter(
                array_map('intval', array_filter($content['cms'], 'is_scalar')),
                static fn (int $id): bool => $id > 0
            ))
            : [];
    }

    /**
     * The content without the page, the rest untouched; null when the block does not link it.
     */
    public static function withoutPage(string $json, int $idPage): ?string
    {
        $content = json_decode($json, true);
        if (!is_array($content) || !is_array($content['cms'] ?? null) || !in_array($idPage, self::pages($json), true)) {
            return null;
        }
        $content['cms'] = array_values(array_filter(
            $content['cms'],
            static fn (mixed $id): bool => !is_scalar($id) || (int) $id !== $idPage
        ));
        $encoded = json_encode($content);

        return false === $encoded ? null : $encoded;
    }
}
