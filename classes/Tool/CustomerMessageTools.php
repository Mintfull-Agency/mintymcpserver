<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tool;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\CustomerMessage\ButtonTarget;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMailer;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageRepository;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageService;
use Mintfull\MintyMcpServer\CustomerMessage\MessageText;
use Mintfull\MintyMcpServer\CustomerMessage\MessageType;
use Mintfull\MintyMcpServer\CustomerMessage\SendLimits;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\ToolDefinition;
use Mintfull\MintyMcpServer\Mcp\ToolProviderInterface;
use Mintfull\MintyMcpServer\Repository\CartRuleRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Support\Args;

/**
 * Typed messages to customers, sent from the shop's own mailbox with a template built from the
 * shop's e-mail theme. Not an e-mailing tool: one to 20 customers per call, a daily cap and a delay
 * between two messages to the same customer, both set in Settings.
 */
final class CustomerMessageTools implements ToolProviderInterface
{
    public function __construct(private readonly CustomerMessageService $messages)
    {
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new CustomerMessageService(
            new CustomerMessageRepository($db),
            new CartRuleRepository($db),
            new CustomerMailer(),
            new ModuleSettings(),
            $logger
        ));
    }

    public function getTools(): array
    {
        return [
            new ToolDefinition(
                'customer_message_send',
                'Send a thank-you or goodwill e-mail to customers',
                'E-mails one to ' . SendLimits::MAX_RECIPIENTS_PER_CALL . ' customers from the shop\'s own mailbox, with a template built from the '
                . 'shop\'s e-mail theme (logo, colours, footer). Type "goodwill": a thank-you or a goodwill gesture, with or without a cart rule '
                . 'reserved to each customer (create one per customer first with cart_rule_create and id_customer; a customer can only get '
                . 'their own). You give data, not an e-mail: a title (also the subject, ' . MessageText::TITLE_MAX_LENGTH . ' characters), one to '
                . MessageText::MAX_PARAGRAPHS . ' short paragraphs (' . MessageText::BODY_MAX_LENGTH . ' characters, plain text, no address nor '
                . 'link) and where the button leads; the module adds the greeting with the first name, the cart rule (code, value, end date, '
                . 'conditions in the customer\'s language), the button and an unsubscribe link. Refused as a whole when one customer does not '
                . 'fit (unsubscribed, already got one within the delay of the shop, cart rule not theirs, not started yet, expired, used up, '
                . 'already used by them as often as allowed, with a code other than letters, digits, - and _, or naming a product whose name '
                . 'reads as an address) or over the '
                . 'daily cap of the shop. dry_run is true by default and shows the e-mail and the recipients: show them to the user. The test '
                . 'and the real sending are two writes, each with its own dry run. Test first: call with test=true (dry run), then with '
                . 'test=true and dry_run=false, which sends the e-mail to your own address only. Then the real sending: call with test=false '
                . '(dry run), and once the user confirms, with test=false and dry_run=false. When the shop requires confirmation, each '
                . 'dry_run=false call passes the confirmation_token of the dry run made with the same arguments: the token of the test does '
                . 'not cover the real sending. '
                . 'Not recorded in the history (changes_list): an e-mail cannot be taken back; customer_messages_list shows what was sent. '
                . 'For news about an order use order_update (customer_message); to answer a customer service thread, customer_thread_reply.',
                [
                    'type' => Schema::enum(MessageType::values(), 'What the message is for. goodwill: a thank-you or a goodwill gesture.'),
                    'recipients' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'maxItems' => SendLimits::MAX_RECIPIENTS_PER_CALL,
                        'description' => sprintf('The customers, %d at most, each once. Either all with a cart rule or none.', SendLimits::MAX_RECIPIENTS_PER_CALL),
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'id_customer' => Schema::id('Customer id.'),
                                'id_cart_rule' => Schema::id('Cart rule reserved to this customer (its id_customer), active and not expired.'),
                            ],
                            'required' => ['id_customer'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'title' => Schema::string(sprintf('Title of the e-mail, also its subject, plain text, %d characters at most.', MessageText::TITLE_MAX_LENGTH)),
                    'message' => Schema::string(sprintf(
                        'The message, plain text, %d to %d paragraphs separated by an empty line, %d characters at most. No greeting (the module '
                        . 'writes "Hello <first name>,"), no web or e-mail address, no < > { }. One language: the one of the customers.',
                        1,
                        MessageText::MAX_PARAGRAPHS,
                        MessageText::BODY_MAX_LENGTH
                    )),
                    'button' => Schema::enum(
                        ButtonTarget::values(),
                        'Where the button leads (default shop): shop (home page), account_vouchers (the vouchers page of the customer account; not for guests), product (needs id_product), contact (contact page).'
                    ),
                    'id_product' => Schema::id('Product of the button when button is "product": active and visible in this shop.'),
                    'test' => Schema::boolean('true: send the e-mail of the first recipient to your own address only (with your first name); customers get nothing and no limit is used.'),
                    'dry_run' => Schema::boolean('true (default): show the e-mail and the recipients, nothing is sent.', true),
                ],
                ['type', 'recipients', 'title', 'message'],
                Capability::CUSTOMER_MESSAGES_SEND,
                fn (Args $args, AuthContext $ctx): array => $this->messages->send(
                    MessageType::from($args->requireEnum('type', MessageType::values())),
                    self::recipients($args),
                    $args->requireString('title', MessageText::TITLE_MAX_LENGTH * 4),
                    $args->requireString('message', MessageText::BODY_MAX_LENGTH * 2),
                    ButtonTarget::from((string) $args->enum('button', ButtonTarget::values(), ButtonTarget::SHOP->value)),
                    $args->int('id_product', null, 1),
                    (bool) $args->bool('test', false),
                    (bool) $args->bool('dry_run', true),
                    $ctx->idShop,
                    [
                        'id' => (int) $ctx->employee->id,
                        'email' => (string) $ctx->employee->email,
                        'firstname' => (string) $ctx->employee->firstname,
                        'lastname' => (string) $ctx->employee->lastname,
                    ],
                    $ctx->token->id > 0 ? $ctx->token->id : null,
                    $ctx->canReadPersonalData()
                ),
                readOnly: false,
                idempotent: false,
                // The texts are messages to customers: the audit log keeps the call, not them.
                logArguments: false,
                alsoRequires: [Capability::CUSTOMERS_READ, Capability::CART_RULES_READ],
                undoable: false,
                openWorld: true
            ),
            new ToolDefinition(
                'customer_messages_list',
                'List the thank-you and goodwill e-mails sent',
                'Lists the e-mails customer_message_send sent from this shop, most recent first: date, type, customer id, cart rule, subject, '
                . 'employee, and whether it went out. Test e-mails to employees are left out unless with_tests=true. Also gives the limits of '
                . 'the shop (per 24 hours, used, left, days between two messages to the same customer). No address nor message text is kept. Read only.',
                [
                    'id_customer' => Schema::id('Only the e-mails sent to this customer.'),
                    'with_tests' => Schema::boolean('true: also the test e-mails sent to employees (default false).'),
                ] + Schema::pagination(),
                [],
                Capability::CUSTOMERS_READ,
                fn (Args $args, AuthContext $ctx): array => $this->messages->history(
                    $ctx->idShop,
                    $args->int('id_customer', null, 1),
                    (bool) $args->bool('with_tests', false),
                    $args->limit(),
                    $args->offset()
                )
            ),
        ];
    }

    /**
     * @return list<array{id_customer: int, id_cart_rule: ?int}>
     */
    private static function recipients(Args $args): array
    {
        $raw = $args->raw('recipients');
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentsException('Argument "recipients" must be an array of {id_customer, id_cart_rule}.', null, ['recipients' => 'invalid']);
        }
        if (count($raw) > SendLimits::MAX_RECIPIENTS_PER_CALL) {
            throw new InvalidArgumentsException(
                sprintf('%d recipients, %d at most per call.', count($raw), SendLimits::MAX_RECIPIENTS_PER_CALL),
                'Split the list. Beyond a few dozen customers, it is a campaign for the shop\'s e-mailing tool.',
                ['recipients' => 'too_many']
            );
        }
        $recipients = [];
        foreach ($raw as $index => $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentsException(sprintf('recipients[%d] must be an object {id_customer, id_cart_rule}.', $index), null, ['recipients' => 'invalid']);
            }
            $unknown = array_diff(array_keys($item), ['id_customer', 'id_cart_rule']);
            if ([] !== $unknown) {
                throw new InvalidArgumentsException(
                    sprintf('recipients[%d] has unknown fields: %s.', $index, implode(', ', $unknown)),
                    'Each recipient is {id_customer, id_cart_rule}: the e-mail address comes from the customer account.',
                    ['recipients' => 'invalid']
                );
            }
            $entry = new Args($item);
            $recipients[] = [
                'id_customer' => $entry->requireInt('id_customer', 1),
                'id_cart_rule' => $entry->int('id_cart_rule', null, 1),
            ];
        }

        return $recipients;
    }
}
