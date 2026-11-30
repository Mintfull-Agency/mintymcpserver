<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

/**
 * Tells the product of a dropped photo from its name: one folder per product, named with
 * its reference or EAN-13, a sub-folder per combination; else the file name
 * ("MINI02_01.jpg" → MINI02). The agent never has to look at the photo.
 */
final class PhotoFolders
{
    private const MIN_KEY_LENGTH = 3;

    /**
     * Keys that may name the product, most specific first: the folders from the deepest,
     * then the file name, cut at each separator from the end.
     *
     * @return list<string> lower case
     */
    public static function candidates(string $name): array
    {
        $parts = explode('/', DroppedImageStore::relativeName($name));
        $file = (string) array_pop($parts);
        $keys = array_reverse($parts);

        $stem = (string) preg_replace('/\.[^.]*$/', '', $file);
        $keys[] = $stem;
        while (preg_match('/^(.+)[\s_.-]+[^\s_.-]*$/', $stem, $match)) {
            $stem = $match[1];
            $keys[] = $stem;
        }

        $keys = array_map(static fn (string $key): string => mb_strtolower(trim($key)), $keys);

        return array_values(array_unique(array_filter($keys, static fn (string $key): bool => mb_strlen($key) >= self::MIN_KEY_LENGTH)));
    }

    /**
     * The product (and combination, 0 for the product as a whole) of each photo: the first
     * of its keys that names a single product. A sub-folder only names a combination of the
     * product its parent folder names: when it names another product, the photo goes on the
     * parent's product, with a note.
     *
     * @param array<int, string> $names photo names by dropped photo id
     * @param array<string, list<array{product: int, combination: int}>> $targets by lower case key
     *
     * @return array<int, array{product: int, combination: int, key: string, note?: string}|array{error: string}> by dropped photo id
     */
    public static function resolve(array $names, array $targets): array
    {
        $resolved = [];
        foreach ($names as $id => $name) {
            $resolved[$id] = self::resolveOne($name, $targets);
        }

        return $resolved;
    }

    /**
     * @param array<string, list<array{product: int, combination: int}>> $targets
     *
     * @return array{product: int, combination: int, key: string, note?: string}|array{error: string}
     */
    private static function resolveOne(string $name, array $targets): array
    {
        $folders = explode('/', DroppedImageStore::relativeName($name));
        array_pop($folders);
        $folders = array_map(static fn (string $folder): string => mb_strtolower(trim($folder)), $folders);

        $error = 'no folder or file name is a reference or EAN-13 of a product of this shop';
        foreach (self::candidates($name) as $key) {
            if (!isset($targets[$key])) {
                continue;
            }
            $parent = self::parentTarget($key, $folders, $targets);
            if (null !== $parent) {
                // A sub-folder only counts for the product its parent folder names.
                $own = array_values(array_filter($targets[$key], static fn (array $t): bool => $t['product'] === $parent['product']));
                if ([] === $own) {
                    return $parent + ['note' => sprintf(
                        'the sub-folder "%s" names another product than its folder "%s": the photo goes on the product of "%s"',
                        $key,
                        $parent['key'],
                        $parent['key']
                    )];
                }
                $target = self::single($own);
            } else {
                $target = self::single($targets[$key]);
            }
            if (null === $target) {
                $error = sprintf('"%s" names several products', $key);
                continue;
            }

            return $target + ['key' => $key];
        }

        return ['error' => $error];
    }

    /**
     * The single product named by the nearest folder above the folder $key, if $key is a folder.
     *
     * @param list<string> $folders lower case, outermost first
     * @param array<string, list<array{product: int, combination: int}>> $targets
     *
     * @return array{product: int, combination: int, key: string}|null
     */
    private static function parentTarget(string $key, array $folders, array $targets): ?array
    {
        $position = array_search($key, array_reverse($folders, true), true);
        if (false === $position) {
            return null;
        }
        for ($i = (int) $position - 1; $i >= 0; --$i) {
            $parentKey = $folders[$i];
            $parent = isset($targets[$parentKey]) ? self::single($targets[$parentKey]) : null;
            if (null !== $parent) {
                return $parent + ['key' => $parentKey];
            }
        }

        return null;
    }

    /**
     * One product, or none when the key is shared by several. Several combinations of
     * one product, or the product itself among them, give the product as a whole.
     *
     * @param list<array{product: int, combination: int}> $targets
     *
     * @return array{product: int, combination: int}|null
     */
    private static function single(array $targets): ?array
    {
        $products = array_values(array_unique(array_column($targets, 'product')));
        if (1 !== count($products)) {
            return null;
        }
        $combinations = array_values(array_unique(array_column($targets, 'combination')));

        return ['product' => $products[0], 'combination' => 1 === count($combinations) ? $combinations[0] : 0];
    }
}
