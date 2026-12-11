<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Service;

use Mintfull\MintyMcpServer\Dto\EntityChanges;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Repository\CustomerRepository;
use Mintfull\MintyMcpServer\Security\ShopAuthority;
use Mintfull\MintyMcpServer\Support\Money;
use Mintfull\MintyMcpServer\Support\ObjectValidator;
use Mintfull\MintyMcpServer\Support\PersonalDataMasker;
use PrestaShop\PrestaShop\Core\Crypto\Hashing;

/**
 * Read-only access to customers. Personal data is masked unless the caller holds personal_data.read.
 */
class CustomerService
{
    /** Customer properties and their tool argument names, for explicit validation messages. */
    private const ARGUMENT_NAMES = ['id_default_group' => 'id_default_group', 'optin' => 'partner_offers'];

    public function __construct(private readonly CustomerRepository $customers)
    {
    }

    /**
     * Creates a customer account through the Customer ObjectModel (core validation, actionObjectCustomer* hooks).
     * The account gets a random unknown password: the customer sets one with "Forgot your password?".
     *
     * @param list<int>|null $groupIds
     *
     * @return array<string, mixed>
     */
    public function create(EntityChanges $changes, ?array $groupIds, int $idShop, int $idLang, bool $revealPersonalData): array
    {
        $email = (string) ($changes->scalarFields['email'] ?? '');
        if ('' === $email) {
            throw new InvalidArgumentsException('Argument "email" is required to create a customer.', 'Pass the customer email address.');
        }
        $this->assertEmailAvailable($email, null, $revealPersonalData);

        $shop = new \Shop($idShop);
        $customer = new \Customer();
        $customer->id_shop = $idShop;
        $customer->id_shop_group = (int) $shop->id_shop_group;
        $customer->id_lang = $idLang;
        $customer->active = true;
        $customer->newsletter = false;
        $customer->optin = false;
        $customer->id_default_group = (int) \Configuration::get('PS_CUSTOMER_GROUP', null, null, $idShop);
        $customer->passwd = (new Hashing())->hash(bin2hex(random_bytes(24)));
        $changes->applyTo($customer);

        $groupIds = $this->resolveGroups($groupIds ?? [(int) $customer->id_default_group], (int) $customer->id_default_group, $idLang, $idShop);
        ObjectValidator::assertValid($customer, self::ARGUMENT_NAMES);

        if (!$customer->add()) {
            throw new ToolException('PrestaShop could not save the new customer (database error).', 'Nothing was created. Retry in a moment.');
        }
        $customer->updateGroup($groupIds);

        return ['created' => true]
            + $this->get((int) $customer->id, $idShop, $idLang, $revealPersonalData)
            + ['note' => 'The account has no known password: the customer sets one with "Forgot your password?" on the shop.'];
    }

    /**
     * @param list<int>|null $groupIds replaces the groups when given
     *
     * @return array<string, mixed>
     */
    public function update(int $idCustomer, EntityChanges $changes, ?array $groupIds, int $idShop, int $idLang, bool $revealPersonalData, \Employee $employee): array
    {
        if ($changes->isEmpty() && null === $groupIds) {
            throw new InvalidArgumentsException('Nothing to update: pass at least one field to change.', 'Add the fields to change, for example active or email.');
        }

        $customer = $this->loadForWrite($idCustomer, $idShop, $employee);
        if (isset($changes->scalarFields['email']) && 0 !== strcasecmp((string) $changes->scalarFields['email'], (string) $customer->email)) {
            $this->assertEmailAvailable((string) $changes->scalarFields['email'], $idCustomer, $revealPersonalData);
        }
        $changes->applyTo($customer);
        if (null === $groupIds && $changes->has('id_default_group')) {
            // The main group must always be one of the customer groups, as the back office enforces.
            $groupIds = array_map('intval', $customer->getGroups());
        }
        if (null !== $groupIds) {
            $groupIds = $this->resolveGroups($groupIds, (int) $customer->id_default_group, $idLang, $idShop);
        }
        ObjectValidator::assertValid($customer, self::ARGUMENT_NAMES);

        if (!$customer->update()) {
            throw new ToolException('PrestaShop could not save the customer changes (database error).', 'The customer was not changed. Retry in a moment.');
        }
        if (null !== $groupIds) {
            $customer->updateGroup($groupIds);
        }

        return ['updated' => true] + $this->get($idCustomer, $idShop, $idLang, $revealPersonalData);
    }

    /**
     * Same two modes as the back office: "allow" deletes the account (the email can register again),
     * "block" keeps it flagged as deleted so the email cannot register again. Orders are kept either way.
     *
     * @return array<string, mixed>
     */
    public function delete(int $idCustomer, string $mode, int $idShop, \Employee $employee, bool $dryRun = false): array
    {
        $customer = $this->loadForWrite($idCustomer, $idShop, $employee);

        if ($dryRun) {
            return [
                'dry_run' => true,
                'id_customer' => $idCustomer,
                'mode' => $mode,
                'note' => ('block' === $mode
                    ? 'The account would be closed and its email could not register again. '
                    : 'The account would be deleted; the email could register again. ')
                    . 'Orders are kept. This cannot be undone: customer_update with active=false disables the account instead. Call again with dry_run=false once the user has confirmed.',
            ];
        }

        if ('block' === $mode) {
            $customer->deleted = true;
            $customer->active = false;
            $done = (bool) $customer->update();
        } else {
            $done = (bool) $customer->delete();
        }

        if (!$done) {
            throw new ToolException('PrestaShop refused to delete the customer.', 'Disable the account instead (customer_update with active=false).');
        }

        return [
            'deleted' => true,
            'id_customer' => $idCustomer,
            'mode' => $mode,
            'note' => 'block' === $mode
                ? 'The account is closed and its email cannot register again. Orders are kept.'
                : 'The account is deleted; the email can register again. Orders are kept.',
        ];
    }

    private function load(int $idCustomer, int $idShop): \Customer
    {
        if (!$this->customers->isVisibleInShop($idCustomer, $idShop)) {
            throw new NotFoundException(sprintf('Customer #%d does not exist in this shop.', $idCustomer), 'Find the right id with customers_search.');
        }

        return new \Customer($idCustomer);
    }

    /**
     * Shop groups may share customers: changing one also requires authority on its own shop.
     */
    private function loadForWrite(int $idCustomer, int $idShop, \Employee $employee): \Customer
    {
        $customer = $this->load($idCustomer, $idShop);
        ShopAuthority::assertManagesAll([(int) $customer->id_shop], $employee, 'customer');

        return $customer;
    }

    private function assertEmailAvailable(string $email, ?int $exceptIdCustomer, bool $revealPersonalData): void
    {
        if (!\Validate::isEmail($email)) {
            throw new InvalidArgumentsException(sprintf('"%s" is not a valid email address.', $email), 'Check the spelling of the email address.', ['email' => 'must be a valid email address']);
        }
        $existing = (int) \Customer::customerExists($email, true, true);
        if ($existing > 0 && $existing !== $exceptIdCustomer) {
            // Without personal data access, this check must not become an email-to-customer lookup.
            throw new ConflictException(
                $revealPersonalData
                    ? sprintf('A customer account already uses %s (customer #%d).', $email, $existing)
                    : 'This email address already has a customer account.',
                $revealPersonalData ? 'Update that customer instead, or use another email address.' : 'Use another email address.'
            );
        }
    }

    /**
     * @param list<int> $groupIds
     *
     * @return list<int>
     */
    private function resolveGroups(array $groupIds, int $defaultGroup, int $idLang, int $idShop): array
    {
        $existing = array_map(static fn (array $group): int => (int) $group['id_group'], \Group::getGroups($idLang, $idShop));
        $groupIds[] = $defaultGroup;
        $groupIds = array_values(array_unique($groupIds));
        $unknown = array_diff($groupIds, $existing);
        if ([] !== $unknown) {
            throw new InvalidArgumentsException(
                sprintf('Unknown customer groups in this shop: %s.', implode(', ', $unknown)),
                'customer_get shows the groups of an existing customer; groups are listed in Customers > Groups in the back office.'
            );
        }

        return $groupIds;
    }


    /**
     * @param array{query?: ?string, date_from?: ?string, date_to?: ?string, newsletter?: ?bool, id_group?: ?int, include_guests?: bool, active?: ?bool} $filters
     *
     * @return array<string, mixed>
     */
    public function search(array $filters, int $idShop, int $limit, int $offset, bool $revealPersonalData): array
    {
        $result = $this->customers->search($filters, $idShop, $limit, $offset, $revealPersonalData);

        return [
            'total' => $result['total'],
            'limit' => $limit,
            'offset' => $offset,
            'personal_data_masked' => !$revealPersonalData,
            'amounts_currency' => (string) \Currency::getIsoCodeById((int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop)),
            'customers' => array_map(static fn (array $row): array => [
                'id_customer' => (int) $row['id_customer'],
                'firstname' => (string) $row['firstname'],
                'lastname' => $revealPersonalData ? (string) $row['lastname'] : PersonalDataMasker::lastName((string) $row['lastname']),
                'email' => $revealPersonalData ? (string) $row['email'] : PersonalDataMasker::email((string) $row['email']),
                'company' => (string) $row['company'],
                'is_guest' => (bool) $row['is_guest'],
                'active' => (bool) $row['active'],
                'newsletter' => (bool) $row['newsletter'],
                'partner_offers' => (bool) $row['optin'],
                'id_default_group' => (int) $row['id_default_group'],
                'registered_at' => (string) $row['date_add'],
                'valid_orders' => (int) $row['valid_orders'],
                'total_spent_tax_excl' => Money::round($row['total_spent']),
            ], $result['rows']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $idCustomer, int $idShop, int $idLang, bool $revealPersonalData): array
    {
        if (!$this->customers->isVisibleInShop($idCustomer, $idShop)) {
            throw new NotFoundException(sprintf('Customer #%d does not exist in this shop.', $idCustomer));
        }

        $customer = new \Customer($idCustomer);
        if (!\Validate::isLoadedObject($customer)) {
            throw new NotFoundException(sprintf('Customer #%d does not exist.', $idCustomer));
        }

        $stats = $this->customers->orderStats($idCustomer, $idShop);
        $validOrders = (int) ($stats['valid_orders'] ?? 0);
        $totalSpent = (float) ($stats['total_spent'] ?? 0);

        $data = [
            'id_customer' => (int) $customer->id,
            'personal_data_masked' => !$revealPersonalData,
            'firstname' => (string) $customer->firstname,
            'lastname' => $revealPersonalData ? (string) $customer->lastname : PersonalDataMasker::lastName((string) $customer->lastname),
            'email' => $revealPersonalData ? (string) $customer->email : PersonalDataMasker::email((string) $customer->email),
            'company' => (string) $customer->company,
            'is_guest' => (bool) $customer->is_guest,
            'active' => (bool) $customer->active,
            'newsletter' => (bool) $customer->newsletter,
            'partner_offers' => (bool) $customer->optin,
            'language' => (string) \Language::getIsoById((int) $customer->id_lang),
            'registered_at' => (string) $customer->date_add,
            'id_default_group' => (int) $customer->id_default_group,
            'groups' => $this->customers->groups($idCustomer, $idLang),
            'stats' => [
                'valid_orders' => $validOrders,
                'total_spent_tax_excl' => Money::round($totalSpent),
                'average_order_tax_excl' => $validOrders > 0 ? Money::round($totalSpent / $validOrders) : 0.0,
                'first_order_at' => $stats['first_order'] ?? null,
                'last_order_at' => $stats['last_order'] ?? null,
                'currency' => (string) \Currency::getIsoCodeById((int) \Configuration::get('PS_CURRENCY_DEFAULT', null, null, $idShop)),
            ],
            'last_orders' => array_map(static fn (array $row): array => [
                'id_order' => (int) $row['id_order'],
                'reference' => (string) $row['reference'],
                'date' => (string) $row['date_add'],
                'total_paid_tax_incl' => Money::round($row['total_paid_tax_incl']),
                'currency' => (string) $row['currency'],
                'state' => (string) $row['state'],
                'valid' => (bool) $row['valid'],
            ], $this->customers->lastOrders($idCustomer, $idShop, $idLang, 10)),
        ];

        if ($revealPersonalData) {
            $data['birthday'] = '0000-00-00' === $customer->birthday ? null : (string) $customer->birthday;
            $data['website'] = (string) $customer->website;
            // A SIRET identifies sole proprietors by name and address in public registries.
            $data['siret'] = (string) $customer->siret;
            $data['addresses'] = array_map(static fn (array $address): array => [
                'id_address' => (int) $address['id_address'],
                'alias' => (string) $address['alias'],
                'firstname' => (string) $address['firstname'],
                'lastname' => (string) $address['lastname'],
                'company' => (string) $address['company'],
                'address1' => (string) $address['address1'],
                'address2' => (string) $address['address2'],
                'postcode' => (string) $address['postcode'],
                'city' => (string) $address['city'],
                'state' => (string) ($address['state'] ?? ''),
                'country' => (string) $address['country'],
                'phone' => (string) $address['phone'],
                'phone_mobile' => (string) $address['phone_mobile'],
                'vat_number' => (string) $address['vat_number'],
            ], $customer->getAddresses($idLang));
        }

        return $data;
    }
}
