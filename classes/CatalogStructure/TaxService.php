<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Creates tax rules groups and their rules through TaxRulesGroup and TaxRule,
 * as International > Taxes > Tax rules does.
 */
class TaxService
{
    public function __construct(private readonly TaxRepository $taxes)
    {
    }

    /**
     * Checks the rows before anything is written.
     *
     * @param list<mixed> $rows the "rules" argument
     *
     * @return list<TaxRuleInput>
     */
    public function parseRules(array $rows): array
    {
        $rules = [];
        $behaviors = array_flip(TaxRepository::BEHAVIORS);
        /** @var array<string, int> $onlyTax index of the this_tax_only row of each country/state */
        $onlyTax = [];
        foreach ($rows as $index => $row) {
            $path = sprintf('rules[%d]', $index);
            if (!is_array($row)) {
                throw new InvalidArgumentsException(sprintf('%s must be an object.', $path), null, [$path => 'object expected']);
            }
            $unknown = array_diff(array_keys($row), ['country', 'state', 'zipcode', 'id_tax', 'behavior', 'description']);
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(sprintf('%s: unknown field %s.', $path, implode(', ', $unknown)), null, [$path => 'unknown field']);
            }
            $iso = is_string($row['country'] ?? null) ? strtoupper(trim($row['country'])) : '';
            $idCountry = '' === $iso ? 0 : (int) $this->taxes->countryId($iso);
            if ($idCountry <= 0) {
                throw new InvalidArgumentsException(sprintf('%s.country: unknown country ISO code "%s".', $path, $iso), 'Use a two-letter ISO code, e.g. "FR".', [$path . '.country' => 'unknown']);
            }
            $idState = 0;
            if (isset($row['state']) && '' !== trim((string) $row['state'])) {
                $idState = (int) $this->taxes->stateId((string) $row['state'], $idCountry);
                if ($idState <= 0) {
                    throw new InvalidArgumentsException(sprintf('%s.state: no state "%s" in %s.', $path, (string) $row['state'], $iso), null, [$path . '.state' => 'unknown']);
                }
            }
            $idTax = $row['id_tax'] ?? null;
            if (is_string($idTax) && ctype_digit($idTax)) {
                $idTax = (int) $idTax;
            }
            if (!is_int($idTax) || $idTax < 0 || ($idTax > 0 && !$this->taxes->taxExists($idTax))) {
                throw new InvalidArgumentsException(
                    sprintf('%s.id_tax: no tax #%s.', $path, is_scalar($idTax) ? (string) $idTax : '?'),
                    'Find the tax with taxes_list; 0 means no tax.',
                    [$path . '.id_tax' => 'unknown tax']
                );
            }
            $behavior = (string) ($row['behavior'] ?? 'this_tax_only');
            if (!isset($behaviors[$behavior])) {
                throw new InvalidArgumentsException(sprintf('%s.behavior must be one of: %s.', $path, implode(', ', TaxRepository::BEHAVIORS)), null, [$path . '.behavior' => 'unknown']);
            }
            [$from, $to] = self::zipcodes((string) ($row['zipcode'] ?? ''), $path);
            $format = '0' === $from ? null : $this->taxes->zipcodeFormat($idCountry);
            foreach (array_diff([$from, $to], ['0']) as $zipcode) {
                if (null !== $format && !self::matchesFormat($zipcode, $format, $iso)) {
                    throw new InvalidArgumentsException(
                        sprintf('%s.zipcode: "%s" is not a postcode of %s (format %s, N = digit, L = letter, C = country code).', $path, $zipcode, $iso, $format),
                        null,
                        [$path . '.zipcode' => 'invalid for the country']
                    );
                }
            }
            // As the back office: once a place has a this_tax_only rule, no other rule may follow for it.
            $place = $idCountry . '-' . $idState;
            if (isset($onlyTax[$place])) {
                throw new InvalidArgumentsException(
                    sprintf('%s: rules[%d] already gives %s%s its only tax (this_tax_only).', $path, $onlyTax[$place], $iso, 0 === $idState ? '' : ' (' . (string) $row['state'] . ')'),
                    'Merge the two rows, or give the first one the behavior combine or one_after_another.',
                    [$path => 'place already has a this_tax_only rule']
                );
            }
            if (0 === $behaviors[$behavior]) {
                $onlyTax[$place] = (int) $index;
            }
            $description = (string) ($row['description'] ?? '');
            if (mb_strlen($description) > 100 || $description !== strip_tags($description)) {
                throw new InvalidArgumentsException(sprintf('%s.description: plain text, 100 characters at most.', $path), null, [$path . '.description' => 'invalid']);
            }
            $rules[] = new TaxRuleInput($idCountry, $idState, $from, $to, $idTax, $behaviors[$behavior], $description);
        }

        return $rules;
    }

    /**
     * Country::checkZipCode() on a format read from the database.
     */
    public static function matchesFormat(string $zipcode, string $format, string $iso): bool
    {
        $pattern = str_replace(['N', 'L', 'C'], ['[0-9]', '[a-zA-Z]', preg_quote($iso, '/')], preg_quote($format, '/'));

        return 1 === preg_match('/^' . $pattern . '$/ui', $zipcode);
    }

    /**
     * "75000" or "75000-75999" (as typed in the back office); empty for every postcode.
     *
     * @return array{string, string}
     */
    public static function zipcodes(string $zipcode, string $path): array
    {
        $zipcode = trim($zipcode);
        if ('' === $zipcode) {
            return ['0', '0'];
        }
        $parts = array_map('trim', explode('-', $zipcode));
        if (count($parts) > 2 || in_array('', $parts, true)) {
            throw new InvalidArgumentsException(sprintf('%s.zipcode: give one postcode or a range such as "75000-75999".', $path), null, [$path . '.zipcode' => 'invalid']);
        }
        foreach ($parts as $part) {
            // Same rule as Validate::isPostCode(), and the size of the column.
            if (1 !== preg_match('/^[a-zA-Z 0-9-]+$/', $part) || mb_strlen($part) > 12) {
                throw new InvalidArgumentsException(sprintf('%s.zipcode: "%s" is not a postcode.', $path, $part), null, [$path . '.zipcode' => 'invalid']);
            }
        }
        if (1 === count($parts) || $parts[0] === $parts[1]) {
            return [$parts[0], '0'];
        }

        return strcmp($parts[0], $parts[1]) > 0 ? [$parts[1], $parts[0]] : [$parts[0], $parts[1]];
    }

    /**
     * Creates the group and its rules; a rule that cannot be written deletes the group again.
     *
     * @param list<TaxRuleInput> $rules
     * @param list<int> $shops
     */
    public function createGroup(string $name, bool $active, array $rules, array $shops): int
    {
        $group = new \TaxRulesGroup();
        $group->name = $name;
        $group->active = $active;
        $group->id_shop_list = $shops;
        ObjectValidator::assertValid($group);
        if (!$group->add()) {
            throw new \RuntimeException('The tax rules group could not be saved.');
        }
        try {
            foreach ($rules as $input) {
                $rule = new \TaxRule();
                $rule->id_tax_rules_group = (int) $group->id;
                $rule->id_country = $input->idCountry;
                $rule->id_state = $input->idState;
                $rule->zipcode_from = $input->zipcodeFrom;
                $rule->zipcode_to = $input->zipcodeTo;
                $rule->id_tax = $input->idTax;
                $rule->behavior = $input->behavior;
                $rule->description = $input->description;
                if (!$rule->add()) {
                    throw new \RuntimeException('A tax rule could not be saved.');
                }
            }
        } catch (\Throwable $e) {
            // Nothing half written: the group goes again with the rules already saved.
            if (!$group->delete()) {
                throw new \RuntimeException(
                    sprintf('A tax rule could not be saved, and the incomplete tax rules group #%d could not be removed: delete it in International > Taxes > Tax rules.', (int) $group->id),
                    0,
                    $e
                );
            }

            throw $e;
        }

        return (int) $group->id;
    }
}
