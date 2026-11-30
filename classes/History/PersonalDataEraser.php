<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\History;

use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Removes a deleted customer from the history (GDPR): every version kept of the customer and of
 * what holds their data (addresses, cart rules, carts...), whatever recorded it, and the records
 * of the running tool call.
 *
 * Runs once the deletion is done, for every deletion of a customer, through Claude or not: a
 * deletion refused by PrestaShop leaves the history untouched.
 */
final class PersonalDataEraser
{
    public function __construct(
        private readonly ChangeStore $store,
        private readonly ModuleLogger $logger,
    ) {
    }

    public function customerDeleted(int $idCustomer): void
    {
        if ($idCustomer <= 0) {
            return;
        }
        ChangeCapture::active()?->personalDataErased($idCustomer);
        try {
            $this->store->forgetCustomer($idCustomer);
        } catch (\Throwable $e) {
            // The customer is deleted all the same: the purge is logged to be done by hand.
            $this->logger->error(sprintf('History: the versions of deleted customer %d could not be removed: %s', $idCustomer, $e->getMessage()), [
                'id_customer' => $idCustomer,
            ]);
        }
    }
}
