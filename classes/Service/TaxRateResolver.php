<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

/**
 * Tax rate of a tax rules group for the shop default country (what a visitor sees by default).
 */
class TaxRateResolver
{
    /** @var array<string, float> */
    private array $cache = [];

    public function rateForGroup(int $idTaxRulesGroup, int $idShop): float
    {
        if ($idTaxRulesGroup <= 0) {
            return 0.0;
        }

        $key = $idTaxRulesGroup . '-' . $idShop;
        if (!isset($this->cache[$key])) {
            $address = new \Address();
            $address->id_country = (int) \Configuration::get('PS_COUNTRY_DEFAULT', null, null, $idShop);
            $address->id_state = 0;
            $address->postcode = '';

            $calculator = \TaxManagerFactory::getManager($address, $idTaxRulesGroup)->getTaxCalculator();
            $this->cache[$key] = round((float) $calculator->getTotalRate(), 3);
        }

        return $this->cache[$key];
    }
}
