<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Dto\EntityChanges;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\AddressService;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Customer addresses. An address is personal data: every tool also requires personal_data.read (alsoRequires).
 */
final class AddressTools implements ToolProviderInterface
{
    private const TEXT_FIELDS = [
        'alias' => 32, 'firstname' => 255, 'lastname' => 255, 'company' => 255, 'vat_number' => 32,
        'address1' => 128, 'address2' => 128, 'postcode' => 12, 'city' => 64, 'phone' => 32,
        'phone_mobile' => 32, 'dni' => 16, 'other' => 300,
    ];

    public function __construct(private readonly AddressService $addresses)
    {
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'address_list',
                'List customer addresses',
                'Lists the active addresses of a customer.',
                ['id_customer' => Schema::id('Customer id.')],
                ['id_customer'],
                Capability::ADDRESSES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->addresses->listForCustomer(
                    $args->requireInt('id_customer', 1),
                    $ctx->idShop,
                    $ctx->idLang
                ),
                logArguments: false,
                alsoRequires: [Capability::PERSONAL_DATA_READ]
            ),
            new ToolDefinition(
                'address_get',
                'Get an address',
                'Returns one customer address.',
                ['id_address' => Schema::id('Address id.')],
                ['id_address'],
                Capability::ADDRESSES_READ,
                fn (Args $args, AuthContext $ctx): array => $this->addresses->get($args->requireInt('id_address', 1), $ctx->idShop, $ctx->idLang),
                logArguments: false,
                alsoRequires: [Capability::PERSONAL_DATA_READ]
            ),
            new ToolDefinition(
                'address_create',
                'Create an address',
                'Adds an address to a customer. First and last names default to the customer ones, the country to the shop country. '
                . 'The country rules of the shop apply (postcode format, state, identification number, required fields).',
                ['id_customer' => Schema::id('Customer id.')] + $this->properties(),
                ['id_customer', 'address1', 'city'],
                Capability::ADDRESSES_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->addresses->create(
                    $args->requireInt('id_customer', 1),
                    $this->changes($args),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->employee
                ),
                readOnly: false,
                idempotent: false,
                logArguments: false,
                alsoRequires: [Capability::PERSONAL_DATA_READ]
            ),
            new ToolDefinition(
                'address_update',
                'Update an address',
                'Updates only the fields passed. An address already used by orders is archived and replaced by a corrected copy '
                . '(the result gives the new id_address), so that past orders keep the address they were shipped to.',
                ['id_address' => Schema::id('Address id.')] + $this->properties(),
                ['id_address'],
                Capability::ADDRESSES_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->addresses->update(
                    $args->requireInt('id_address', 1),
                    $this->changes($args),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                logArguments: false,
                alsoRequires: [Capability::PERSONAL_DATA_READ]
            ),
            new ToolDefinition(
                'address_delete',
                'Delete an address',
                'Deletes a customer address. An address used by past orders is archived instead (hidden from the customer, kept on the orders). '
                . 'dry_run is true by default: it says which of the two would happen; call again with dry_run=false once the user confirmed.',
                [
                    'id_address' => Schema::id('Address id.'),
                    'dry_run' => Schema::boolean('true (default): describe the deletion, nothing is deleted.'),
                ],
                ['id_address'],
                Capability::ADDRESSES_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->addresses->delete(
                    $args->requireInt('id_address', 1),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->employee,
                    (bool) $args->bool('dry_run', true)
                ),
                readOnly: false,
                destructive: true,
                idempotent: false,
                alsoRequires: [Capability::PERSONAL_DATA_READ]
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function properties(): array
    {
        $properties = [];
        foreach (array_keys(self::TEXT_FIELDS) as $field) {
            $properties[$field] = Schema::string(match ($field) {
                'alias' => 'Name of the address for the customer, e.g. "Home" or "Office".',
                'dni' => 'Identification number, when the country requires it.',
                'other' => 'Additional information.',
                default => ucfirst(str_replace('_', ' ', $field)) . '.',
            });
        }

        return $properties + [
            'country' => Schema::string('Country ISO code, e.g. FR. Defaults to the shop country.'),
            'state' => Schema::string('State ISO code, for countries with states (e.g. US, IT).'),
        ];
    }

    private function changes(Args $args): EntityChanges
    {
        $scalar = [];
        foreach (self::TEXT_FIELDS as $field => $max) {
            if ($args->has($field)) {
                $scalar[$field] = trim((string) $args->string($field, null, $max));
            }
        }
        $extra = [];
        foreach (['country', 'state'] as $field) {
            if ($args->has($field)) {
                $extra[$field] = strtoupper(trim((string) $args->string($field, null, 7)));
            }
        }

        return new EntityChanges($scalar, [], $extra);
    }
}
