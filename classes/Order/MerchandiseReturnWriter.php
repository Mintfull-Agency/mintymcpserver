<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Order;

use Mintfull\MintyMcpServer\Support\CoreFeatures;

/**
 * What the Merchandise Returns page of the back office does, through the same core objects:
 * the status is saved by the OrderReturn ObjectModel (actionObject* hooks), the customer gets
 * the core "order_return_state" e-mail with the same subject and variables, a product line is
 * removed by OrderReturn::deleteOrderReturnDetail().
 *
 * Kept apart from MerchandiseReturnService so the decisions can be tested without PrestaShop.
 */
class MerchandiseReturnWriter
{
    public const MAIL_TEMPLATE = 'order_return_state';
    private const SUBJECT = 'Your order return status has changed';

    public function __construct(private readonly MerchandiseReturnRepository $repository)
    {
    }

    public function behaviour(): ReturnStatusBehaviour
    {
        $environment = getenv('PS_FF_MERCHANDISE_RETURN');

        return ReturnStatusBehaviour::detect(
            $this->repository->featureFlagState(),
            false === $environment || '' === $environment ? null : filter_var($environment, FILTER_VALIDATE_BOOLEAN),
            CoreFeatures::returnStatusHandlerSendsEmail(),
            CoreFeatures::returnLinesCancellable()
        );
    }

    public function updateState(int $idOrderReturn, int $idOrderReturnState): bool
    {
        $orderReturn = new \OrderReturn($idOrderReturn);
        if (!\Validate::isLoadedObject($orderReturn)) {
            return false;
        }
        $orderReturn->state = $idOrderReturnState;

        return (bool) $orderReturn->update();
    }

    /**
     * Marks every line of the return cancelled, as the legacy page of PrestaShop 9.2 does for a status that cancels the return.
     */
    public function cancelLines(int $idOrderReturn): void
    {
        if (CoreFeatures::returnLinesCancellable()) {
            \OrderReturn::setCancelledStatus($idOrderReturn, true);
        }
    }

    /**
     * Name of the status in the order language, as the e-mail shows it (default language as a fallback).
     */
    public function stateName(int $idOrderReturnState, int $idLang): string
    {
        $state = new \OrderReturnState($idOrderReturnState);
        $names = is_array($state->name) ? $state->name : [];

        return (string) ($names[$idLang] ?? $names[(int) \Configuration::get('PS_LANG_DEFAULT')] ?? '');
    }

    public function subject(int $idLang): string
    {
        $language = new \Language($idLang);

        return \Context::getContext()->getTranslator()->trans(self::SUBJECT, [], 'Emails.Subject', (string) $language->locale);
    }

    /**
     * Sends the status e-mail as the back office does, in the order language and shop.
     *
     * @param array<string, mixed> $return row of MerchandiseReturnRepository::find()
     * @param array<string, string> $templateVars
     */
    public function sendStatusEmail(array $return, array $templateVars, string $subject): bool
    {
        $idShop = (int) $return['id_shop'];
        \ShopUrl::cacheMainDomainForShop($idShop);

        return (bool) \Mail::Send(
            (int) $return['order_id_lang'],
            self::MAIL_TEMPLATE,
            $subject,
            $templateVars,
            (string) $return['email'],
            trim((string) $return['firstname'] . ' ' . (string) $return['lastname']),
            null,
            null,
            null,
            null,
            _PS_MAIL_DIR_,
            // false: a mail failure is reported to the caller instead of ending the request.
            false,
            $idShop
        );
    }

    /**
     * Product lines still counted in the return (OrderReturn::countProduct(), lines not cancelled from 9.2).
     */
    public function countLines(int $idOrderReturn): int
    {
        $orderReturn = new \OrderReturn($idOrderReturn);

        return \Validate::isLoadedObject($orderReturn) ? (int) $orderReturn->countProduct() : 0;
    }

    public function removeLine(int $idOrderReturn, int $idOrderDetail, int $idCustomization): bool
    {
        return (bool) \OrderReturn::deleteOrderReturnDetail($idOrderReturn, $idOrderDetail, $idCustomization);
    }

    /**
     * Address the customer sends the parcel to: the shop address printed on the return form (PDF).
     */
    public function shopAddress(int $idShop): string
    {
        $address = (new \Shop($idShop))->getAddress();

        return trim(str_replace(["\r", "\n"], ' ', (string) \AddressFormat::generateAddress($address, [], ', ', ' ')), ', ');
    }

    /**
     * What decides whether the customer can file a return for an order (Order::isReturnable()).
     *
     * @return array{state_paid: bool, state_shipped: bool, delivery_date: ?string, days_since_delivery: ?int, core_returnable: bool}
     */
    public function eligibility(int $idOrder): array
    {
        $order = new \Order($idOrder);
        $state = $order->getCurrentOrderState();
        $delivery = (string) $order->delivery_date;
        $hasDelivery = '' !== $delivery && !str_starts_with($delivery, '0000');
        $days = null;
        if ($hasDelivery) {
            // Same count as Order::getNumberOfDays(): calendar days between the delivery date and today.
            $days = (int) (new \DateTimeImmutable(substr($delivery, 0, 10)))->diff(new \DateTimeImmutable('today'))->format('%r%a');
        }

        return [
            'state_paid' => $state instanceof \OrderState && (bool) $state->paid,
            'state_shipped' => $state instanceof \OrderState && (bool) $state->shipped,
            'delivery_date' => $hasDelivery ? $delivery : null,
            'days_since_delivery' => $days,
            'core_returnable' => (bool) $order->isReturnable(),
        ];
    }
}
