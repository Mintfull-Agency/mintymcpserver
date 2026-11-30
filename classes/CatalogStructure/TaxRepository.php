<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Reads taxes (rates) and tax rules groups with their rules per country.
 */
class TaxRepository extends SqlReader
{
    /** Behavior column of a tax rule => its name. */
    public const BEHAVIORS = [0 => 'this_tax_only', 1 => 'combine', 2 => 'one_after_another'];

    /**
     * Taxes are not tied to a shop. Deleted ones (kept for past orders) are left out.
     *
     * @return list<array{id_tax: int, name: string, rate: float, active: bool}>
     */
    public function taxes(int $idLang, ?string $query, ?bool $active): array
    {
        $rows = $this->rows(
            'SELECT t.`id_tax`, tl.`name`, t.`rate`, t.`active` FROM ' . self::table('tax') . ' t'
            . ' LEFT JOIN ' . self::table('tax_lang') . ' tl ON tl.`id_tax` = t.`id_tax` AND tl.`id_lang` = ' . $idLang
            . ' WHERE t.`deleted` = 0'
            . (null === $query || '' === trim($query) ? '' : ' AND tl.`name` LIKE ' . self::contains($query))
            . (null === $active ? '' : ' AND t.`active` = ' . (int) $active)
            . ' ORDER BY t.`id_tax`'
        );

        return array_map(static fn (array $row): array => [
            'id_tax' => (int) $row['id_tax'],
            'name' => (string) $row['name'],
            'rate' => (float) $row['rate'],
            'active' => (bool) $row['active'],
        ], $rows);
    }

    public function countryId(string $iso): ?int
    {
        $id = (int) $this->db->getValue('SELECT `id_country` FROM ' . self::table('country') . ' WHERE `iso_code` = \'' . pSQL(strtoupper(trim($iso))) . '\'');

        return $id > 0 ? $id : null;
    }

    /**
     * Postcode format of a country that asks for a postcode ("NNNNN", N digit, L letter, C ISO code), null when none is checked.
     */
    public function zipcodeFormat(int $idCountry): ?string
    {
        $row = $this->row('SELECT `need_zip_code`, `zip_code_format` FROM ' . self::table('country') . ' WHERE `id_country` = ' . $idCountry);
        if (null === $row || !(bool) $row['need_zip_code'] || '' === (string) $row['zip_code_format']) {
            return null;
        }

        return (string) $row['zip_code_format'];
    }

    public function stateId(string $iso, int $idCountry): ?int
    {
        $id = (int) $this->db->getValue(
            'SELECT `id_state` FROM ' . self::table('state') . ' WHERE `id_country` = ' . $idCountry . ' AND `iso_code` = \'' . pSQL(strtoupper(trim($iso))) . '\''
        );

        return $id > 0 ? $id : null;
    }

    public function taxExists(int $idTax): bool
    {
        return (bool) $this->db->getValue('SELECT 1 FROM ' . self::table('tax') . ' WHERE `deleted` = 0 AND `id_tax` = ' . $idTax);
    }

    /**
     * A live tax rules group of the shop.
     *
     * @return array{id_tax_rules_group: int, name: string, active: bool, date_add: string, date_upd: string}|null
     */
    public function group(int $idGroup, int $idShop): ?array
    {
        $row = $this->row(
            'SELECT g.`id_tax_rules_group`, g.`name`, g.`active`, g.`date_add`, g.`date_upd` FROM ' . self::table('tax_rules_group') . ' g'
            . ' INNER JOIN ' . self::table('tax_rules_group_shop') . ' s ON s.`id_tax_rules_group` = g.`id_tax_rules_group` AND s.`id_shop` = ' . $idShop
            . ' WHERE g.`deleted` = 0 AND g.`id_tax_rules_group` = ' . $idGroup
        );

        return null === $row ? null : [
            'id_tax_rules_group' => (int) $row['id_tax_rules_group'],
            'name' => (string) $row['name'],
            'active' => (bool) $row['active'],
            'date_add' => (string) $row['date_add'],
            'date_upd' => (string) $row['date_upd'],
        ];
    }

    /**
     * Rules of a group, in the order of its edit page, optionally for one country.
     *
     * @return list<array<string, mixed>>
     */
    public function rules(int $idGroup, int $idLang, ?int $idCountry): array
    {
        $rows = $this->rows(
            'SELECT tr.`id_tax_rule`, c.`iso_code` AS country, cl.`name` AS country_name, st.`iso_code` AS state, st.`name` AS state_name,'
            . ' tr.`zipcode_from`, tr.`zipcode_to`, tr.`behavior`, tr.`id_tax`, tl.`name` AS tax_name, t.`rate`, tr.`description`'
            . ' FROM ' . self::table('tax_rule') . ' tr'
            . ' LEFT JOIN ' . self::table('country') . ' c ON c.`id_country` = tr.`id_country`'
            . ' LEFT JOIN ' . self::table('country_lang') . ' cl ON cl.`id_country` = tr.`id_country` AND cl.`id_lang` = ' . $idLang
            . ' LEFT JOIN ' . self::table('state') . ' st ON st.`id_state` = tr.`id_state`'
            . ' LEFT JOIN ' . self::table('tax') . ' t ON t.`id_tax` = tr.`id_tax`'
            . ' LEFT JOIN ' . self::table('tax_lang') . ' tl ON tl.`id_tax` = tr.`id_tax` AND tl.`id_lang` = ' . $idLang
            . ' WHERE tr.`id_tax_rules_group` = ' . $idGroup . (null === $idCountry ? '' : ' AND tr.`id_country` = ' . $idCountry)
            . ' ORDER BY tr.`id_tax_rule`'
        );

        return array_map(static fn (array $row): array => [
            'id_tax_rule' => (int) $row['id_tax_rule'],
            'country' => (string) $row['country'],
            'country_name' => (string) $row['country_name'],
            'state' => '' === (string) $row['state'] ? null : (string) $row['state'],
            'state_name' => '' === (string) $row['state_name'] ? null : (string) $row['state_name'],
            'zipcode_from' => in_array((string) $row['zipcode_from'], ['', '0'], true) ? null : (string) $row['zipcode_from'],
            'zipcode_to' => in_array((string) $row['zipcode_to'], ['', '0'], true) ? null : (string) $row['zipcode_to'],
            'behavior' => self::BEHAVIORS[(int) $row['behavior']] ?? 'this_tax_only',
            'id_tax' => (int) $row['id_tax'],
            'tax_name' => 0 === (int) $row['id_tax'] ? null : (string) $row['tax_name'],
            'rate' => (float) $row['rate'],
            'description' => (string) $row['description'],
        ], $rows);
    }

    /**
     * Products of the shop that take this tax rules group.
     */
    public function productsCount(int $idGroup, int $idShop): int
    {
        return $this->count(
            'SELECT COUNT(*) FROM ' . self::table('product_shop') . ' WHERE `id_shop` = ' . $idShop . ' AND `id_tax_rules_group` = ' . $idGroup
        );
    }
}
