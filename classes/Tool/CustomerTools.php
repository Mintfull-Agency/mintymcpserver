<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Dto\EntityChanges;
use Mintfull\MintyMcpServer\Exception\ForbiddenException;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Service\CustomerService;
use Mintfull\MintyMcpServer\Support\Args;
use Mintfull\MintyMcpServer\Support\DryRun;
use Mintfull\MintyMcpServer\Support\LanguageResolver;

final class CustomerTools implements ToolProviderInterface
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly LanguageResolver $languages,
    ) {
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'customers_search',
                'Search customers',
                'Searches customer accounts (read only) by name, email, company or id, with order count and total spent (tax excluded, '
                . 'valid orders). Without personal_data.read, last names and emails are masked and cannot be searched: '
                . 'the query then matches first names, companies and ids only.',
                [
                    'query' => Schema::string('Name, email, company or id to look for.'),
                    'registered_from' => Schema::date('Accounts created on or after this day.'),
                    'registered_to' => Schema::date('Accounts created on or before this day.'),
                    'newsletter' => Schema::boolean('Filter on newsletter subscription.'),
                    'active' => Schema::boolean('Filter on enabled accounts.'),
                    'id_group' => Schema::id('Only members of this customer group.'),
                    'include_guests' => Schema::boolean('Include guest checkouts (false by default).'),
                ] + Schema::pagination(),
                [],
                Capability::CUSTOMERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->customers->search(
                    [
                        'query' => $args->string('query', null, 128),
                        'date_from' => $args->dateTime('registered_from'),
                        'date_to' => $args->dateTime('registered_to', true),
                        'newsletter' => $args->bool('newsletter'),
                        'active' => $args->bool('active'),
                        'id_group' => $args->int('id_group', null, 1),
                        'include_guests' => (bool) $args->bool('include_guests', false),
                    ],
                    $ctx->idShop,
                    $args->limit(),
                    $args->offset(),
                    $ctx->canReadPersonalData()
                ),
                logArguments: false
            ),
            new ToolDefinition(
                'customer_get',
                'Get a customer',
                'Returns a customer account (read only): groups, order statistics and last orders. Addresses, phone numbers and birthday '
                . 'are only returned when this connection holds personal_data.read.',
                ['id_customer' => Schema::id('Customer id.')],
                ['id_customer'],
                Capability::CUSTOMERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->customers->get(
                    $args->requireInt('id_customer', 1),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->canReadPersonalData()
                )
            ),
            new ToolDefinition(
                'customer_create',
                'Create a customer',
                'Creates a customer account. The account gets no known password: the customer sets one with "Forgot your password?" '
                . 'on the shop. No email is sent. Fails if the email already has an account.',
                $this->properties(true),
                ['firstname', 'lastname', 'email'],
                Capability::CUSTOMERS_CREATE,
                fn (Args $args, AuthContext $ctx): array => $this->customers->create(
                    $this->changes($args, $ctx),
                    $args->intList('group_ids', 20),
                    $ctx->idShop,
                    $this->idLang($args, $ctx),
                    $ctx->canReadPersonalData()
                ),
                readOnly: false,
                idempotent: false,
                logArguments: false
            ),
            new ToolDefinition(
                'customer_update',
                'Update a customer',
                'Updates only the fields passed. group_ids REPLACES the groups of the customer. Set active=false to block logins without deleting.',
                ['id_customer' => Schema::id('Customer id.')] + $this->properties(false),
                ['id_customer'],
                Capability::CUSTOMERS_UPDATE,
                fn (Args $args, AuthContext $ctx): array => $this->customers->update(
                    $args->requireInt('id_customer', 1),
                    $this->changes($args, $ctx),
                    $args->intList('group_ids', 20),
                    $ctx->idShop,
                    $ctx->idLang,
                    $ctx->canReadPersonalData(),
                    $ctx->employee
                ),
                readOnly: false,
                destructive: true,
                logArguments: false
            ),
            new ToolDefinition(
                'customer_delete',
                'Delete a customer',
                'Deletes a customer account; orders are kept. mode "allow" (default) lets the email register again, '
                . 'mode "block" closes the account and keeps the email from registering again. A deleted account cannot be undone. '
                . 'Runs as a dry run by default: confirm with the user, then call again with dry_run=false.',
                [
                    'id_customer' => Schema::id('Customer id.'),
                    'mode' => Schema::enum(['allow', 'block'], 'allow: the email can register again (default). block: it cannot.'),
                    'dry_run' => Schema::boolean(DryRun::SCHEMA_DEFAULT_TRUE, true),
                ],
                ['id_customer'],
                Capability::CUSTOMERS_DELETE,
                fn (Args $args, AuthContext $ctx): array => $this->customers->delete(
                    $args->requireInt('id_customer', 1),
                    (string) $args->enum('mode', ['allow', 'block'], 'allow'),
                    $ctx->idShop,
                    $ctx->employee,
                    (bool) $args->bool('dry_run', true)
                ),
                readOnly: false,
                destructive: true,
                idempotent: false
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function properties(bool $creation): array
    {
        return [
            'firstname' => Schema::string('First name.'),
            'lastname' => Schema::string('Last name.'),
            'email' => Schema::string('Email address (unique per shop).'),
            'company' => Schema::string('Company name (B2B).'),
            'siret' => Schema::string('SIRET number (B2B, France).'),
            'website' => Schema::string('Website.'),
            'birthday' => Schema::date('Birth date.'),
            'newsletter' => Schema::boolean('Subscribed to the newsletter.'),
            'partner_offers' => Schema::boolean('Accepts partner offers.'),
            'active' => Schema::boolean($creation ? 'Account enabled (true by default).' : 'Enable or disable the account.'),
            'id_default_group' => Schema::id('Main customer group (prices and discounts).'),
            'group_ids' => Schema::idList('All the customer groups.'),
            'note' => Schema::string('Private note, visible only in the back office.'),
            'language' => Schema::language(),
        ];
    }

    private function changes(Args $args, AuthContext $ctx): EntityChanges
    {
        if ($args->has('note') && !($ctx->can(Capability::CUSTOMERS_CREATE) && $ctx->can(Capability::CUSTOMERS_UPDATE))) {
            // The back office saves the private note with "create" AND "update" on the Customers page.
            throw new ForbiddenException(
                'Writing the private note needs both "customers.create" and "customers.update", as in the back office.',
                'Remove the note, or use an access with both rights.'
            );
        }

        $scalar = [];
        foreach (['firstname' => 255, 'lastname' => 255, 'email' => 255, 'company' => 255, 'siret' => 14, 'website' => 128, 'note' => 65000] as $argument => $max) {
            if ($args->has($argument)) {
                $scalar[$argument] = trim((string) $args->string($argument, null, $max));
            }
        }
        if ($args->has('birthday')) {
            $scalar['birthday'] = (string) $args->date('birthday');
        }
        foreach (['newsletter' => 'newsletter', 'partner_offers' => 'optin', 'active' => 'active'] as $argument => $property) {
            if ($args->has($argument)) {
                $scalar[$property] = (bool) $args->bool($argument);
            }
        }
        if ($args->has('newsletter') && true === $args->bool('newsletter')) {
            $scalar['newsletter_date_add'] = date('Y-m-d H:i:s');
        }
        if ($args->has('id_default_group')) {
            $scalar['id_default_group'] = (int) $args->int('id_default_group', null, 1);
        }
        if ($args->has('language')) {
            $scalar['id_lang'] = $this->idLang($args, $ctx);
        }

        return new EntityChanges($scalar);
    }

    private function idLang(Args $args, AuthContext $ctx): int
    {
        return $this->languages->resolveIdLang($args->string('language', null, 5), $ctx->idShop, $ctx->idLang);
    }
}
