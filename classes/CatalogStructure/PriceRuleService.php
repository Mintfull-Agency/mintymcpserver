<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\History\ChangeCapture;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Writes catalog price rules through SpecificPriceRule, in the order of the back office
 * (save, conditions, then apply to the products they pick).
 */
class PriceRuleService
{
    private const NULL_DATE = '0000-00-00 00:00:00';

    public function create(PriceRuleInput $input): int
    {
        $rule = new \SpecificPriceRule();
        self::fill($rule, $input);
        ObjectValidator::assertValid($rule, ['id_group' => 'group_id', 'from' => 'date_from', 'to' => 'date_to']);
        if (!$rule->add()) {
            throw new \RuntimeException('The catalog price rule could not be saved.');
        }
        try {
            $this->writeConditions($rule, $input->conditionGroups);
            $rule->apply();
        } catch (\Throwable $e) {
            // Nothing half written: the rule goes again with its conditions and prices.
            $rule->delete();

            throw $e;
        }

        return (int) $rule->id;
    }

    public function update(int $idRule, PriceRuleInput $input, bool $conditionsChanged): void
    {
        $rule = new \SpecificPriceRule($idRule);
        self::fill($rule, $input);
        ObjectValidator::assertValid($rule, ['id_group' => 'group_id', 'from' => 'date_from', 'to' => 'date_to']);
        if (!$rule->update()) {
            throw new \RuntimeException(sprintf('The catalog price rule %d could not be saved.', $idRule));
        }
        if ($conditionsChanged) {
            // Conditions are rewritten by SQL, out of reach of the history: undoing the rest would
            // leave the new conditions in place. The call is listed, not undone.
            ChangeCapture::active()?->markIncomplete();
            $rule->deleteConditions();
            $this->writeConditions($rule, $input->conditionGroups);
        }
        // Resets the specific prices of the rule and writes them again with the new values.
        $rule->apply();
    }

    public function delete(int $idRule): void
    {
        $rule = new \SpecificPriceRule($idRule);
        if (!$rule->delete()) {
            throw new \RuntimeException(sprintf('The catalog price rule %d could not be deleted.', $idRule));
        }
    }

    /**
     * @param list<list<array{type: string, id: int}>> $groups
     */
    private function writeConditions(\SpecificPriceRule $rule, array $groups): void
    {
        foreach ($groups as $group) {
            $conditions = array_map(static fn (array $condition): array => ['type' => $condition['type'], 'value' => $condition['id']], $group);
            if (false === $rule->addConditions($conditions)) {
                throw new \RuntimeException('A condition of the catalog price rule could not be saved.');
            }
        }
    }

    private static function fill(\SpecificPriceRule $rule, PriceRuleInput $input): void
    {
        $rule->name = $input->name;
        $rule->id_shop = $input->idShop;
        $rule->id_currency = $input->idCurrency;
        $rule->id_country = $input->idCountry;
        $rule->id_group = $input->idGroup;
        $rule->from_quantity = $input->fromQuantity;
        $rule->price = $input->price;
        $rule->reduction_type = $input->reductionType;
        $rule->reduction = $input->reduction;
        $rule->reduction_tax = $input->reductionTax;
        $rule->from = '' === $input->from ? self::NULL_DATE : $input->from;
        $rule->to = '' === $input->to ? self::NULL_DATE : $input->to;
    }
}
