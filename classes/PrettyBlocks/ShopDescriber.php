<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\PrettyBlocks;

use Mintfull\MintyMcpServer\Support\LanguageResolver;

/**
 * The shop the tools work on and its active languages, as shown in tool results and prompts.
 */
class ShopDescriber
{
    public function __construct(private readonly LanguageResolver $languages)
    {
    }

    /**
     * @return array{shop: array{id: int, name: string, url: string}, languages: list<array{id: int, iso_code: string, name: string}>}
     */
    public function describe(int $idShop): array
    {
        $shop = new \Shop($idShop);

        return [
            'shop' => ['id' => $idShop, 'name' => (string) $shop->name, 'url' => $shop->getBaseURL(true)],
            'languages' => array_map(static fn (array $language): array => [
                'id' => $language['id_lang'],
                'iso_code' => $language['iso_code'],
                'name' => $language['name'],
            ], $this->languages->languages($idShop)),
        ];
    }
}
