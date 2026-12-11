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
        [$copyNames, $linkRewrites] = $this->copyTexts($texts, $names ?? []);

        $contents = $this->repository->contents($idSource, $idShop);
        if (!$withImages) {
            $contents['images'] = 0;
        }
        $warnings = $this->identifierWarnings($source, $idSource, $idShop);
        $notes = $this->notes($idSource, $idShop, $contents);
        $isoCodes = $this->isoCodes($idShop);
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
                'warnings' => $warnings['list'],
                'warnings_count' => $warnings['count'],
                'notes' => $notes,
                'note' => 'Nothing was created. ' . DryRun::USUALLY_REVERTIBLE,
            ];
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
                $linkRewrites[$id] = $this->gateway->linkRewrite($given[$id]);
                continue;
            }
            $pattern = $this->gateway->copyNamePattern($id);
            $names[$id] = mb_substr(sprintf($pattern, $text['name']), 0, self::NAME_MAX_LENGTH);
            $linkRewrites[$id] = $this->gateway->linkRewrite(mb_substr(sprintf($pattern, $text['link_rewrite']), 0, self::NAME_MAX_LENGTH));
        }

        return [$names, $linkRewrites];
    }

    /**
     * The identifiers the copy keeps: PrestaShop does not require them to be unique, but feeds,
     * marketplaces and ERP links usually do.
     *
     * @param array{reference: string, ean13: string, upc: string, mpn: string} $source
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
        foreach ($this->repository->combinationIdentifiers($idSource, $idShop, self::MAX_WARNINGS + 1) as $combination) {
            foreach (ProductDuplicationRepository::IDENTIFIERS as $field) {
                if ('' === $combination[$field]) {
                    continue;
                }
                ++$count;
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
     * @param array<string, int> $contents
     *
     * @return list<string>
     */
    private function notes(int $idSource, int $idShop, array $contents): array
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
        // Each combination, image and specific price is an object of the history, and so is the stock line of each combination.
        $objects = 1 + 2 * $contents['combinations'] + $contents['images'] + $contents['specific_prices'];
        if ($objects >= ChangeRecording::MAX_OBJECTS) {
            $notes[] = sprintf(
                'The copy makes about %d objects, more than the history keeps for one change (%d): change_revert will not be able to delete it; '
                . 'product_delete will.',
                $objects,
                ChangeRecording::MAX_OBJECTS
            );
        }

        return $notes;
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
