<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * One validated row of a tax rules group: the tax a country (state, postcode range) pays.
 */
final class TaxRuleInput
{
    public function __construct(
        public readonly int $idCountry,
        public readonly int $idState,
        public readonly string $zipcodeFrom,
        public readonly string $zipcodeTo,
        public readonly int $idTax,
        public readonly int $behavior,
        public readonly string $description,
    ) {
    }
}
