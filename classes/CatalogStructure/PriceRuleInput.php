<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * The fields of a catalog price rule, as SpecificPriceRule stores them.
 */
final class PriceRuleInput
{
    /**
     * @param float $reduction an amount, or a percentage as shown in the back office (10 = 10 %)
     * @param float $price fixed price tax excluded, -1 to keep the product price
     * @param list<list<array{type: string, id: int}>> $conditionGroups
     */
    public function __construct(
        public readonly string $name,
        public readonly int $idShop,
        public readonly int $idCurrency,
        public readonly int $idCountry,
        public readonly int $idGroup,
        public readonly int $fromQuantity,
        public readonly float $price,
        public readonly string $reductionType,
        public readonly float $reduction,
        public readonly bool $reductionTax,
        public readonly string $from,
        public readonly string $to,
        public readonly array $conditionGroups,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'id_shop' => $this->idShop,
            'id_currency' => $this->idCurrency,
            'id_country' => $this->idCountry,
            'id_group' => $this->idGroup,
            'from_quantity' => $this->fromQuantity,
            'price' => $this->price,
            'reduction_type' => $this->reductionType,
            'reduction' => $this->reduction,
            'reduction_tax' => $this->reductionTax,
            'date_from' => $this->from,
            'date_to' => $this->to,
            'conditions' => $this->conditionGroups,
        ];
    }
}
