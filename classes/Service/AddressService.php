<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Dto\EntityChanges;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\ObjectValidator;

/**
 * Customer addresses through the Address ObjectModel, with the country rules of the back office
 * (postcode format, state, identification number, required fields set in Customers > Addresses).
 */
class AddressService
{
    public function __construct(private readonly CustomerRepository $customers)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function listForCustomer(int $idCustomer, int $idShop, int $idLang): array
    {
        $this->assertCustomer($idCustomer, $idShop);
        $customer = new \Customer($idCustomer);

        return [
            'id_customer' => $idCustomer,
            'addresses' => array_map(static fn (array $row): array => self::present(new \Address((int) $row['id_address'], $idLang)), $customer->getAddresses($idLang)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $idAddress, int $idShop, int $idLang): array
    {
        return self::present($this->load($idAddress, $idShop, $idLang));
    }

    /**
     * @return array<string, mixed>
     */
    public function create(int $idCustomer, EntityChanges $changes, int $idShop, int $idLang, \Employee $employee): array
    {
        $this->assertCustomer($idCustomer, $idShop);
        $customer = new \Customer($idCustomer);
        ShopAuthority::assertManagesAll([(int) $customer->id_shop], $employee, 'customer');

        $address = new \Address();
        $address->id_customer = $idCustomer;
        $address->alias = 'Address';
        $address->firstname = (string) $customer->firstname;
        $address->lastname = (string) $customer->lastname;
        $address->id_country = (int) \Configuration::get('PS_COUNTRY_DEFAULT', null, null, $idShop);
        $this->apply($address, $changes);
        $this->validate($address);

        if (!$address->add()) {
            throw new ToolException('PrestaShop could not save the new address (database error).', 'Nothing was created. Retry in a moment.');
        }

        return ['created' => true] + self::present(new \Address((int) $address->id, $idLang));
    }

    /**
     * An address already used by an order is never modified in place (the order must keep the address it
     * was shipped to): like the shop front office, a corrected copy is created and the old one archived.
     *
     * @return array<string, mixed>
     */
    public function update(int $idAddress, EntityChanges $changes, int $idShop, int $idLang, \Employee $employee): array
    {
        if ($changes->isEmpty()) {
            throw new InvalidArgumentsException('Nothing to update: pass at least one field to change.', 'Add the fields to change, for example address1 or phone.');
        }

        $address = $this->loadForWrite($idAddress, $idShop, $idLang, $employee);
        $usedByOrders = (bool) $address->isUsed();

        if ($usedByOrders) {
            $copy = clone $address;
            $copy->id = null;
            $copy->force_id = false;
            $this->apply($copy, $changes);
            $this->validate($copy);
            if (!$copy->add()) {
                throw new ToolException('PrestaShop could not save the corrected address (database error).', 'The address was not changed. Retry in a moment.');
            }
            $address->deleted = true;
            if (!$address->update()) {
                $copy->delete();
                throw new ToolException('PrestaShop could not archive the old address (database error).', 'Nothing was changed. Retry in a moment.');
            }

            return ['updated' => true, 'replaced_address' => $idAddress]
                + self::present(new \Address((int) $copy->id, $idLang))
                + ['note' => sprintf('Address #%d is used by past orders, so it was archived and replaced by this new address.', $idAddress)];
        }

        $this->apply($address, $changes);
        $this->validate($address);
        if (!$address->update()) {
            throw new ToolException('PrestaShop could not save the address changes (database error).', 'The address was not changed. Retry in a moment.');
        }

        return ['updated' => true] + self::present(new \Address($idAddress, $idLang));
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(int $idAddress, int $idShop, int $idLang, \Employee $employee, bool $dryRun = false): array
    {
        $address = $this->loadForWrite($idAddress, $idShop, $idLang, $employee);
        $usedByOrders = (bool) $address->isUsed();

        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_address' => $idAddress,
                'used_by_orders' => $usedByOrders,
                'note' => ($usedByOrders
                    ? 'The address is used by past orders: it would be archived (hidden from the customer) and stay on those orders.'
                    : 'The address would be deleted.')
                    . ' Nothing was deleted. ' . DryRun::USUALLY_REVERTIBLE,
            ];
        }

        // Address::delete() archives (deleted flag) an address used by orders instead of removing it.
        if (!$address->delete()) {
            throw new ToolException('PrestaShop refused to delete the address.', 'Retry in a moment, or delete it from the back office (Customers > Addresses).');
        }

        return [
            'deleted' => true,
            'id_address' => $idAddress,
            'note' => $usedByOrders
                ? 'The address is used by past orders: it was archived (hidden from the customer) and stays on those orders.'
                : 'The address was deleted.',
        ];
    }

    private function load(int $idAddress, int $idShop, int $idLang): \Address
    {
        $address = new \Address($idAddress, $idLang);
        if (!\Validate::isLoadedObject($address) || $address->deleted || (int) $address->id_customer <= 0
            || !$this->customers->isVisibleInShop((int) $address->id_customer, $idShop)
        ) {
            throw new NotFoundException(sprintf('Address #%d does not exist in this shop.', $idAddress), 'List the addresses of the customer with address_list.');
        }

        return $address;
    }

    /**
     * Shop groups may share customers: changing an address also requires authority on the customer shop.
     */
    private function loadForWrite(int $idAddress, int $idShop, int $idLang, \Employee $employee): \Address
    {
        $address = $this->load($idAddress, $idShop, $idLang);
        ShopAuthority::assertManagesAll([(int) (new \Customer((int) $address->id_customer))->id_shop], $employee, 'customer');

        return $address;
    }

    private function assertCustomer(int $idCustomer, int $idShop): void
    {
        if (!$this->customers->isVisibleInShop($idCustomer, $idShop)) {
            throw new NotFoundException(sprintf('Customer #%d does not exist in this shop.', $idCustomer), 'Find the right id with customers_search.');
        }
    }

    private function apply(\Address $address, EntityChanges $changes): void
    {
        $changes->applyTo($address);

        if (isset($changes->extra['country'])) {
            $idCountry = (int) \Country::getByIso((string) $changes->extra['country'], true);
            if ($idCountry <= 0) {
                throw new InvalidArgumentsException(
                    sprintf('Unknown or disabled country "%s".', (string) $changes->extra['country']),
                    'Use a two-letter ISO code of a country enabled in International > Locations > Countries (for example FR, BE, CH).',
                    ['country' => 'unknown or disabled']
                );
            }
            $address->id_country = $idCountry;
            if (!isset($changes->extra['state'])) {
                $address->id_state = 0;
            }
        }

        if (isset($changes->extra['state'])) {
            $idState = (int) \State::getIdByIso((string) $changes->extra['state'], (int) $address->id_country);
            if ($idState <= 0) {
                throw new InvalidArgumentsException(
                    sprintf('Unknown state "%s" for this country.', (string) $changes->extra['state']),
                    'Use the state ISO code listed in International > Locations > States.',
                    ['state' => 'unknown for this country']
                );
            }
            $address->id_state = $idState;
        }
    }

    private function validate(\Address $address): void
    {
        $country = new \Country((int) $address->id_country);
        $fields = [];

        if ($country->need_zip_code) {
            if ('' === trim((string) $address->postcode)) {
                $fields['postcode'] = 'is required for this country';
            } elseif (!$country->checkZipCode((string) $address->postcode)) {
                $fields['postcode'] = sprintf(
                    'does not match the format of this country (%s, where N = digit, L = letter, C = country code)',
                    (string) $country->zip_code_format
                );
            }
        }
        if ($country->contains_states && (int) $address->id_state <= 0) {
            $fields['state'] = 'is required for this country (ISO code of the state)';
        }
        if ($country->need_identification_number && '' === trim((string) $address->dni)) {
            $fields['dni'] = 'is required for this country (identification number)';
        }
        foreach ((array) $address->validateFieldsRequiredDatabase() as $field => $error) {
            $fields[is_string($field) ? $field : (string) $error] = 'is required by the shop settings (Customers > Addresses)';
        }

        if ([] !== $fields) {
            $lines = [];
            foreach ($fields as $field => $problem) {
                $lines[] = $field . ' ' . $problem;
            }
            throw new InvalidArgumentsException(
                'The address is incomplete for this country: ' . implode('; ', $lines) . '.',
                'Add the missing values and call the tool again. Nothing was saved.',
                $fields
            );
        }

        ObjectValidator::assertValid($address);
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(\Address $address): array
    {
        return [
            'id_address' => (int) $address->id,
            'id_customer' => (int) $address->id_customer,
            'alias' => (string) $address->alias,
            'firstname' => (string) $address->firstname,
            'lastname' => (string) $address->lastname,
            'company' => (string) $address->company,
            'vat_number' => (string) $address->vat_number,
            'address1' => (string) $address->address1,
            'address2' => (string) $address->address2,
            'postcode' => (string) $address->postcode,
            'city' => (string) $address->city,
            'country' => (string) \Country::getIsoById((int) $address->id_country),
            'country_name' => (string) $address->country,
            'state' => $address->id_state ? (string) \State::getNameById((int) $address->id_state) : null,
            'phone' => (string) $address->phone,
            'phone_mobile' => (string) $address->phone_mobile,
            'dni' => (string) $address->dni,
            'other' => (string) $address->other,
        ];
    }
}
