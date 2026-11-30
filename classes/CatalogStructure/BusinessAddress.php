<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Support\ObjectValidator;
use Mintfull\MintyMcpServer\Tool\Schema;

/**
 * The postal address of a brand or a supplier (a professional address, not a customer's), written
 * on PrestaShop's Address object with the same country, state and postcode rules as the back office.
 */
final class BusinessAddress
{
    /** Tool argument => Address property, for the plain text fields. */
    public const TEXT_FIELDS = [
        'company' => 'company',
        'firstname' => 'firstname',
        'lastname' => 'lastname',
        'address1' => 'address1',
        'address2' => 'address2',
        'postcode' => 'postcode',
        'city' => 'city',
        'phone' => 'phone',
        'phone_mobile' => 'phone_mobile',
        'vat_number' => 'vat_number',
        'dni' => 'dni',
        'other' => 'other',
    ];

    /**
     * JSON Schema properties of an address.
     *
     * @param bool $withContact whether the contact name is asked (brand addresses)
     *
     * @return array<string, array<string, mixed>>
     */
    public static function properties(bool $withContact): array
    {
        $properties = [
            'company' => Schema::string('Company name.'),
            'address1' => Schema::string('Street and number.'),
            'address2' => Schema::string('Address complement.'),
            'postcode' => Schema::string('Postcode, in the format of the country.'),
            'city' => Schema::string('City.'),
            'country' => Schema::string('Country ISO code, e.g. "FR".'),
            'state' => Schema::string('State ISO code, for countries with states.'),
            'phone' => Schema::string('Phone.'),
            'phone_mobile' => Schema::string('Mobile phone.'),
            'vat_number' => Schema::string('VAT number.'),
            'dni' => Schema::string('Identification number, for countries that require one.'),
            'other' => Schema::string('Other information.'),
        ];
        if ($withContact) {
            $properties = ['firstname' => Schema::string('First name of the contact.'), 'lastname' => Schema::string('Last name of the contact.')] + $properties;
        }

        return $properties;
    }

    /**
     * Applies the given values (only those present) to the address.
     *
     * @param array<string, mixed> $values tool argument => value
     */
    public static function apply(\Address $address, array $values): void
    {
        foreach (self::TEXT_FIELDS as $argument => $property) {
            if (!array_key_exists($argument, $values) || null === $values[$argument]) {
                continue;
            }
            if (!is_string($values[$argument])) {
                throw new InvalidArgumentsException(sprintf('%s must be a string.', $argument), null, [$argument => 'string expected']);
            }
            $address->{$property} = trim($values[$argument]);
        }
        if (isset($values['country'])) {
            $idCountry = (int) \Country::getByIso((string) $values['country'], true);
            if ($idCountry <= 0) {
                throw new InvalidArgumentsException(
                    sprintf('Unknown or disabled country "%s".', (string) $values['country']),
                    'Use the two-letter ISO code of a country enabled in International > Locations > Countries (FR, BE, CH...).',
                    ['country' => 'unknown or disabled']
                );
            }
            $address->id_country = $idCountry;
            if (!isset($values['state'])) {
                $address->id_state = 0;
            }
        }
        if (isset($values['state'])) {
            $idState = (int) \State::getIdByIso((string) $values['state'], (int) $address->id_country);
            if ($idState <= 0) {
                throw new InvalidArgumentsException(
                    sprintf('Unknown state "%s" for this country.', (string) $values['state']),
                    'Use the state ISO code listed in International > Locations > States.',
                    ['state' => 'unknown for this country']
                );
            }
            $address->id_state = $idState;
        }
    }

    /**
     * Country rules (postcode format, state, identification number) and the core field rules.
     */
    public static function validate(\Address $address): void
    {
        $fields = [];
        if ((int) $address->id_country <= 0) {
            $fields['country'] = 'is required (ISO code)';
        } else {
            $country = new \Country((int) $address->id_country);
            if ($country->need_zip_code) {
                if ('' === trim((string) $address->postcode)) {
                    $fields['postcode'] = 'is required for this country';
                } elseif (!$country->checkZipCode((string) $address->postcode)) {
                    $fields['postcode'] = sprintf('does not match the format of this country (%s, N = digit, L = letter, C = country code)', (string) $country->zip_code_format);
                }
            }
            if ($country->contains_states && (int) $address->id_state <= 0) {
                $fields['state'] = 'is required for this country (ISO code of the state)';
            }
            if ($country->need_identification_number && '' === trim((string) $address->dni)) {
                $fields['dni'] = 'is required for this country';
            }
        }
        if ([] !== $fields) {
            $lines = [];
            foreach ($fields as $field => $problem) {
                $lines[] = $field . ' ' . $problem;
            }
            throw new InvalidArgumentsException(
                'The address is incomplete: ' . implode('; ', $lines) . '.',
                'Add the missing values and call again. Nothing was saved.',
                $fields
            );
        }
        ObjectValidator::assertValid($address);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(\Address $address): array
    {
        $result = ['id_address' => (int) $address->id];
        foreach (self::TEXT_FIELDS as $argument => $property) {
            $result[$argument] = (string) $address->{$property};
        }

        return $result + [
            'country' => (string) \Country::getIsoById((int) $address->id_country),
            'state' => (int) $address->id_state > 0 ? (string) \State::getNameById((int) $address->id_state) : null,
        ];
    }
}
