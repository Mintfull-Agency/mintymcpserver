<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * Normalises the tags of one language, as the back office does: comma separated,
 * trimmed, without empties nor duplicates, each one a valid PrestaShop tag name.
 */
final class TagList
{
    /** Tag::$definition: name size. */
    public const MAX_LENGTH = 32;

    public const MAX_TAGS = 30;

    /**
     * @param mixed $value a comma separated string or a list of strings; '' or [] removes every tag
     *
     * @return list<string>
     */
    public static function parse(mixed $value, string $field): array
    {
        if (is_string($value)) {
            $items = explode(',', $value);
        } elseif (is_array($value) && array_is_list($value)) {
            $items = [];
            foreach ($value as $item) {
                if (!is_string($item)) {
                    throw new InvalidArgumentsException(sprintf('Argument "%s" must only contain strings.', $field));
                }
                if (str_contains($item, ',')) {
                    throw new InvalidArgumentsException(
                        sprintf('Tag "%s" in "%s" contains a comma.', $item, $field),
                        'PrestaShop separates tags with commas: pass each tag as its own item, without commas.'
                    );
                }
                $items[] = $item;
            }
        } else {
            throw new InvalidArgumentsException(sprintf(
                'Argument "%s" must be a comma separated string or an array of strings.',
                $field
            ));
        }

        $tags = [];
        $seen = [];
        foreach ($items as $item) {
            $tag = trim((string) preg_replace('/\s+/u', ' ', $item));
            if ('' === $tag) {
                continue;
            }
            if (mb_strlen($tag) > self::MAX_LENGTH) {
                throw new InvalidArgumentsException(
                    sprintf('Tag "%s" in "%s" exceeds %d characters.', $tag, $field, self::MAX_LENGTH),
                    sprintf('Shorten the tag: PrestaShop stores tags of %d characters at most.', self::MAX_LENGTH)
                );
            }
            // Validate::isGenericName (< > { }), which Tag::addTags() applies, plus = kept out of the storefront markup.
            if (1 !== preg_match('/^[^<>={}]*$/u', $tag)) {
                throw new InvalidArgumentsException(
                    sprintf('Tag "%s" in "%s" contains a forbidden character.', $tag, $field),
                    'Remove the characters < > = { } from the tag.'
                );
            }
            $key = mb_strtolower($tag);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tags[] = $tag;
        }

        if (count($tags) > self::MAX_TAGS) {
            throw new InvalidArgumentsException(sprintf('Argument "%s" cannot contain more than %d tags.', $field, self::MAX_TAGS));
        }

        return $tags;
    }
}
