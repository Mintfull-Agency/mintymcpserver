<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\CatalogStructure\ShopScope;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\History\ChangeRecording;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * product_duplicate: a disabled copy of a product on the shop of the token, as the "Duplicate"
 * action of the back office makes it (ProductDuplicationGateway), previewed first.
 *
 * Combinations are always copied: the core duplication has no option to leave them out. Images
 * can be left out, as the legacy back office allowed ("duplicate without images").
 */
class ProductDuplicator
{
    /** Back-office limit of a product name (ProductSettings::MAX_NAME_LENGTH). */
    public const NAME_MAX_LENGTH = 128;

    /** Duplicated identifiers listed at most; the count says how many there are. */
    public const MAX_WARNINGS = 50;

    /**
     * Image files a copy may write at most (each image in every product format, plus the original):
     * copying more could exceed max_execution_time and leave a half-made copy.
     */
    public const MAX_IMAGE_FILES = 1500;

    private const PRODUCT_TABLE = 'product';

    public function __construct(
        private readonly ProductDuplicationRepository $repository,
        private readonly ProductDuplicationGateway $gateway,
        private readonly ShopScope $scope,
        private readonly LanguageResolver $languages,
    ) {
    }

    /**
     * @param array<int, string>|null $names name of the copy by id_lang, null for the "copy of" names of the core
     *
     * @return array<string, mixed>
     */
    public function duplicate(int $idSource, ?array $names, bool $withImages, bool $dryRun, int $idShop, int $idLang, \Employee $employee): array
    {
        $source = $this->repository->source($idSource, $idShop);
        if (null === $source) {
            throw new NotFoundException(sprintf('Product #%d does not exist in this shop.', $idSource), 'Find the product with products_search. Nothing was created.');
        }
        $texts = $this->repository->texts($idSource, $idShop);
        $given = $names ?? [];
        [$copyNames, $linkRewrites] = $this->copyTexts($texts, $given);

        $contents = $this->repository->contents($idSource, $idShop);
        if (!$withImages) {
            $contents['images'] = 0;
        }
        $warnings = $this->identifierWarnings($source, $idSource, $idShop);
        $isoCodes = $this->isoCodes($idShop);
        $notes = $this->notes($idSource, $idShop);
        $ignored = array_values(array_diff(array_keys($given), array_keys($texts)));
        if ([] !== $ignored) {
            $notes[] = sprintf(
                'The name given for %s was not used: the product has no text in that language on this shop, so the copy has none either.',
                implode(', ', array_map(static fn (int $id): string => $isoCodes[$id] ?? ('#' . $id), $ignored))
            );
        }
        $extraFormats = $this->gateway->extraImageFormats();
        if ($withImages && $contents['images'] > 0 && [] !== $extraFormats) {
            $notes[] = sprintf(
                'Only the JPEG files of the images are copied, as the back office does: regenerate the %s thumbnails of the copy '
                . '(Design > Image settings > Regenerate thumbnails, products) for the shop to serve them.',
                implode(' and ', array_map('strtoupper', $extraFormats))
            );
        }
        $tooLarge = $this->tooLarge(
            $contents['combinations'],
            $withImages ? $this->repository->allImageCount($idSource) : 0,
            $this->repository->allSpecificPriceCount($idSource)
        );
        $sourceName = (string) ($texts[$idLang]['name'] ?? '');

        $answer = [
            'source' => [
                'id_product' => $idSource,
                'name' => $sourceName,
                'reference' => $source['reference'],
                'product_type' => $source['product_type'],
                'active' => $source['active'],
            ],
            'name' => self::byIso($copyNames, $isoCodes),
            'link_rewrite' => self::byIso($linkRewrites, $isoCodes),
            'active' => false,
            'with_images' => $withImages,
        ];

        if ($dryRun) {
            return ['dry_run' => true] + $answer + [
                'will_copy' => $contents,
                'too_large' => null !== $tooLarge,
                'too_large_reason' => $tooLarge,
                'warnings' => $warnings['list'],
                'warnings_count' => $warnings['count'],
                'notes' => $notes,
                'note' => 'Nothing was created. ' . DryRun::USUALLY_REVERTIBLE,
            ];
        }

        if (null !== $tooLarge) {
            throw new InvalidArgumentsException(
                $tooLarge,
                'Duplicate it in the back office (Catalog > Products > Duplicate). Nothing was created.',
                ['id_product' => 'too large to copy in one call']
            );
        }

        $idCopy = $this->gateway->duplicate($idSource, $idShop, $copyNames, $linkRewrites, $withImages, (int) $employee->id);

        return ['duplicated' => true, 'id_product' => $idCopy] + $answer + [
            'copied' => $this->repository->contents($idCopy, $idShop),
            'warnings' => $warnings['list'],
            'warnings_count' => $warnings['count'],
            'notes' => $notes,
            'note' => sprintf(
                'Product #%d was created disabled. Check it with product_get, then enable it with product_update (active=true). '
                . 'change_revert deletes the copy (it needs products.delete).',
                $idCopy
            ),
        ];
    }

    /**
     * Names and friendly URLs of the copy in every language of the source: the given name, or
     * "copy of <name>" as the back office names it, cut to the length of the field.
     *
     * @param array<int, array{name: string, link_rewrite: string}> $texts
     * @param array<int, string> $given
     *
     * @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function copyTexts(array $texts, array $given): array
    {
        $names = [];
        $linkRewrites = [];
        foreach ($given as $id => $name) {
            $name = trim($name);
            if ('' === $name) {
                throw new InvalidArgumentsException('Argument "name" cannot be empty.', 'Give a name, or leave it out for the "copy of" names of the back office. Nothing was created.', ['name' => 'empty']);
            }
            if (!$this->gateway->isValidName($name)) {
                throw new InvalidArgumentsException(
                    'Argument "name" must not contain the characters < > ; = # { }.',
                    'Remove those characters. Nothing was created.',
                    ['name' => 'invalid characters']
                );
            }
            $given[$id] = $name;
        }

        foreach ($texts as $id => $text) {
            if (isset($given[$id])) {
                $names[$id] = $given[$id];
                $linkRewrites[$id] = self::cutSlug($this->gateway->linkRewrite($given[$id]));
                continue;
            }
            $pattern = $this->gateway->copyNamePattern($id);
            $names[$id] = mb_substr(sprintf($pattern, $text['name']), 0, self::NAME_MAX_LENGTH);
            $linkRewrites[$id] = self::cutSlug($this->gateway->linkRewrite(sprintf($pattern, $text['link_rewrite'])));
        }

        return [$names, $linkRewrites];
    }

    /**
     * A friendly URL within the length of the field, cut at the last hyphen when there is one: transliteration
     * (PS_ALLOW_ACCENTED_CHARS_URL off) can make the slug of a valid name longer than the name.
     */
    public static function cutSlug(string $slug): string
    {
        if (mb_strlen($slug) <= self::NAME_MAX_LENGTH) {
            return $slug;
        }
        $cut = mb_substr($slug, 0, self::NAME_MAX_LENGTH);
        $hyphen = mb_strrpos($cut, '-');

        return false !== $hyphen && $hyphen > 0 ? mb_substr($cut, 0, $hyphen) : $cut;
    }

    /**
     * The identifiers the copy keeps: PrestaShop does not require them to be unique, but feeds,
     * marketplaces and ERP links usually do.
     *
     * @param array{reference: string, ean13: string, upc: string, isbn: string, mpn: string} $source
     *
     * @return array{list: list<array{field: string, value: string, combination_id: int|null, message: string}>, count: int}
     */
    private function identifierWarnings(array $source, int $idSource, int $idShop): array
    {
        $list = [];
        $count = 0;
        foreach (ProductDuplicationRepository::IDENTIFIERS as $field) {
            if ('' !== $source[$field]) {
                ++$count;
                $list[] = [
                    'field' => $field,
                    'value' => $source[$field],
                    'combination_id' => null,
                    'message' => sprintf('The %s "%s" of product #%d will exist twice: change it on the copy with product_update.', $field, $source[$field], $idSource),
                ];
            }
        }
        // The sample is limited, the count is not.
        $count += $this->repository->combinationIdentifierCount($idSource, $idShop);
        foreach ($this->repository->combinationIdentifiers($idSource, $idShop, self::MAX_WARNINGS) as $combination) {
            foreach (ProductDuplicationRepository::IDENTIFIERS as $field) {
                if ('' === $combination[$field]) {
                    continue;
                }
                if (count($list) < self::MAX_WARNINGS) {
                    $list[] = [
                        'field' => $field,
                        'value' => $combination[$field],
                        'combination_id' => $combination['id_product_attribute'],
                        'message' => sprintf(
                            'The %s "%s" of combination #%d will exist twice: change it on the combination of the copy with combination_update.',
                            $field,
                            $combination[$field],
                            $combination['id_product_attribute']
                        ),
                    ];
                }
            }
        }

        return ['list' => array_slice($list, 0, self::MAX_WARNINGS), 'count' => $count];
    }

    /**
     * @return list<string>
     */
    private function notes(int $idSource, int $idShop): array
    {
        $notes = [
            'The copy is always created disabled, with no stock (set it with stock_set_quantity): the stock is not copied, '
            . 'so the copy does not add sellable quantities nobody received.',
        ];
        $otherShops = array_values(array_diff($this->scope->links()->shopsOf(self::PRODUCT_TABLE, $idSource), [$idShop]));
        if ([] !== $otherShops) {
            $notes[] = sprintf(
                'The product is also on %s: the copy is created on this shop only, as the back office duplicates in a single shop context.',
                implode(', ', array_map(static fn (array $shop): string => sprintf('"%s" (#%d)', $shop['name'], $shop['id_shop']), $this->scope->describe($otherShops)))
            );
        }
        return $notes;
    }

    /**
     * Why the copy cannot be made within one call, null when it can. Within the history limit,
     * the copy is always recorded whole, so change_revert can delete it.
     *
     * @param int $copiedImages images the core clones, those of other shops included (deleted again afterwards)
     * @param int $copiedPrices specific prices the core clones, those of other shops included (deleted again afterwards)
     */
    private function tooLarge(int $combinations, int $copiedImages, int $copiedPrices): ?string
    {
        // The product and each combination (with the stock line of each), each image and each specific price is an
        // object of the history. The other relations are written by SQL: the history does not record them.
        $objects = 2 + 2 * $combinations + $copiedImages + $copiedPrices;
        if ($objects >= ChangeRecording::MAX_OBJECTS) {
            return sprintf(
                'Product too large to duplicate here: its %d combinations, %d images and %d specific prices make about %d objects, '
                . 'more than one change of the history holds (%d), so the copy could not be undone.',
                $combinations,
                $copiedImages,
                $copiedPrices,
                $objects,
                ChangeRecording::MAX_OBJECTS
            );
        }
        $files = $copiedImages * ($this->gateway->productImageFormats() + 1);
        if ($files > self::MAX_IMAGE_FILES) {
            return sprintf(
                'Product too large to duplicate here: its %d images make %d image files to copy (every product format), more than %d in one call.',
                $copiedImages,
                $files,
                self::MAX_IMAGE_FILES
            );
        }

        return null;
    }

    /**
     * @return array<int, string> id_lang => ISO code
     */
    private function isoCodes(int $idShop): array
    {
        $codes = [];
        foreach ($this->languages->languages($idShop) as $language) {
            $codes[(int) $language['id_lang']] = (string) $language['iso_code'];
        }

        return $codes;
    }

    /**
     * @param array<int, string> $values
     * @param array<int, string> $isoCodes
     *
     * @return array<string, string>
     */
    private static function byIso(array $values, array $isoCodes): array
    {
        $result = [];
        foreach ($values as $id => $value) {
            if (isset($isoCodes[$id])) {
                $result[$isoCodes[$id]] = $value;
            }
        }

        return $result;
    }
}
