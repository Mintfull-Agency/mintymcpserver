<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\ToolException;

/**
 * Writes brands (Manufacturer) and suppliers (Supplier), their addresses and logos, through the
 * core objects, as Catalog > Brands & Suppliers does.
 */
class CompanyService extends StructureWriter
{
    public function __construct(
        \Db $db,
        private readonly CompanyRepository $companies,
        private readonly RemoteImage $images,
    ) {
        parent::__construct($db);
    }

    /**
     * @param array<string, array<int, string>> $texts language values by property
     * @param list<int> $shops
     */
    public function create(string $kind, string $name, bool $active, array $texts, array $shops): int
    {
        $company = self::object($kind, null);
        $company->name = $name;
        $company->active = $active;
        foreach ($texts as $property => $values) {
            self::setLang($company, $property, $values);
        }
        $company->id_shop_list = $shops;
        $this->save($company, [], $kind);

        return (int) $company->id;
    }

    /**
     * @param array<string, array<int, string>> $texts language values by property
     */
    public function update(string $kind, int $id, int $idShop, ?string $name, ?bool $active, array $texts): void
    {
        $company = self::object($kind, $id);
        if (null !== $name) {
            $company->name = $name;
        }
        if (null !== $active) {
            $company->active = $active;
        }
        foreach ($texts as $property => $values) {
            self::setLang($company, $property, $values);
        }
        $company->id_shop_list = [$idShop];
        $this->save($company, [], $kind);
    }

    /**
     * Deletes the brand or supplier everywhere, with its logo and addresses.
     *
     * @param list<int> $shops every shop of it
     *
     * @return int addresses deleted
     */
    public function delete(string $kind, int $id, int $idShop, array $shops): int
    {
        $addresses = CompanyRepository::MANUFACTURER === $kind
            ? $this->companies->brandAddressIds($idShop, $id, 1000, 0)
            : array_filter([$this->companies->supplierAddressId($id)]);
        $company = self::object($kind, $id);
        $company->id_shop_list = $shops;
        if (!AllShopsContext::run($idShop, static fn (): bool => (bool) $company->delete())) {
            throw new \RuntimeException(sprintf('The %s %d could not be deleted.', $kind, $id));
        }
        $left = 0;
        foreach ($addresses as $idAddress) {
            $address = new \Address((int) $idAddress);
            // Manufacturer::delete() already removed one of them.
            if (\Validate::isLoadedObject($address) && !$address->deleted && !$address->delete()) {
                ++$left;
            }
        }

        return count($addresses) - $left;
    }

    public function setLogo(string $kind, int $id, string $url, int $idShop): void
    {
        [$directory, $scope] = CompanyRepository::MANUFACTURER === $kind ? [_PS_MANU_IMG_DIR_, 'manufacturers'] : [_PS_SUPP_IMG_DIR_, 'suppliers'];
        $this->images->store($url, $idShop, $directory, $id, $scope, $kind . '_mini_' . $id . '.jpg');
    }

    public function deleteLogo(string $kind, int $id): void
    {
        if (!self::object($kind, $id)->deleteImage(true)) {
            throw new ToolException('The logo could not be removed.', 'Remove it from the back office page.');
        }
    }

    public function logoUrl(string $kind, int $id): ?string
    {
        [$directory, $public] = CompanyRepository::MANUFACTURER === $kind ? [_PS_MANU_IMG_DIR_, _THEME_MANU_DIR_] : [_PS_SUPP_IMG_DIR_, _THEME_SUP_DIR_];
        if (!is_file($directory . $id . '.jpg')) {
            return null;
        }

        return (string) \Context::getContext()->link->getMediaLink($public . $id . '.jpg');
    }

    public function address(int $idAddress): \Address
    {
        return new \Address($idAddress);
    }

    /**
     * Creates or updates an address of a brand, or the address of a supplier.
     *
     * @param array<string, mixed> $values tool argument => value
     */
    public function saveAddress(string $kind, int $idCompany, ?int $idAddress, array $values): int
    {
        $address = self::prepareAddress($kind, $idCompany, $idAddress, $values);
        BusinessAddress::validate($address);
        if (!($address->id ? $address->update() : $address->add())) {
            throw new \RuntimeException('The address could not be saved.');
        }

        return (int) $address->id;
    }

    /**
     * Checks a new address, or the change of an existing one, without saving it,
     * so that a refusal comes before anything is written.
     *
     * @param array<string, mixed> $values tool argument => value
     */
    public function checkAddress(string $kind, array $values, ?int $idAddress = null): void
    {
        BusinessAddress::validate(self::prepareAddress($kind, 0, $idAddress, $values));
    }

    public function deleteAddress(int $idAddress): void
    {
        $address = new \Address($idAddress);
        if (!$address->delete()) {
            throw new \RuntimeException(sprintf('The address %d could not be deleted.', $idAddress));
        }
    }

    /**
     * @param array<string, mixed> $values tool argument => value
     */
    private static function prepareAddress(string $kind, int $idCompany, ?int $idAddress, array $values): \Address
    {
        $address = new \Address($idAddress);
        if (null === $idAddress) {
            $address->alias = $kind;
            if (CompanyRepository::MANUFACTURER === $kind) {
                $address->id_manufacturer = $idCompany;
            } else {
                // The back office gives a supplier address this placeholder contact.
                $address->id_supplier = $idCompany;
                $address->firstname = 'supplier';
                $address->lastname = 'supplier';
            }
        }
        BusinessAddress::apply($address, $values);

        return $address;
    }

    private static function object(string $kind, ?int $id): \Manufacturer|\Supplier
    {
        return CompanyRepository::MANUFACTURER === $kind ? new \Manufacturer($id) : new \Supplier($id);
    }
}
