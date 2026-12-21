<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\CustomerMessage\CustomerMailer;
use Mintfull\MintyMcpServer\CustomerMessage\CustomerMessageRepository;
use Mintfull\MintyMcpServer\CustomerMessage\UnsubscribeToken;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The link at the bottom of a thank-you or goodwill e-mail (customer_message_send):
 * {shop}/module/mintymcpserver/unsubscribe?t=<id_customer>-<signature>.
 *
 * GET asks for a confirmation and POST records it, so a mail scanner that opens every link does
 * not unsubscribe the customer. The signed token is the only key: no login is needed, and nobody
 * can unsubscribe another customer without their link. Order and account e-mails are not concerned.
 */
class MintyMcpServerUnsubscribeModuleFrontController extends ModuleFrontController
{
    private const DOMAIN = 'Modules.Mintymcpserver.Shop';

    /** @var bool */
    public $ssl = true;

    public function initContent(): void
    {
        parent::initContent();

        $token = (string) Tools::getValue('t');
        $idShop = (int) $this->context->shop->id;
        $idCustomer = UnsubscribeToken::forShop()->customerId($token, $idShop);
        $state = 'invalid';
        if (CustomerMailer::TEST_UNSUBSCRIBE_TOKEN === $token) {
            // The link of a test e-mail (customer_message_send with test): shows the page, unsubscribes nobody.
            $state = 'test';
        } elseif (null !== $idCustomer) {
            $repository = new CustomerMessageRepository(Db::getInstance());
            if ($repository->isOptedOut($idCustomer, $idShop)) {
                $state = 'done';
            } elseif ('POST' === ($_SERVER['REQUEST_METHOD'] ?? 'GET') && Tools::getValue('confirm')) {
                $state = $repository->optOut($idCustomer, $idShop) ? 'done' : 'error';
            } else {
                $state = 'confirm';
            }
        }

        $this->context->smarty->assign([
            'mmcpState' => $state,
            'mmcpToken' => null !== $idCustomer ? $token : '',
            'mmcpAction' => $this->context->link->getModuleLink($this->module->name, 'unsubscribe', [], true),
            'mmcpShopName' => (string) Configuration::get('PS_SHOP_NAME'),
        ]);
        $this->setTemplate('module:mintymcpserver/views/templates/front/unsubscribe.tpl');
    }

    /**
     * @return array<string, mixed>
     */
    public function getTemplateVarPage(): array
    {
        $page = parent::getTemplateVarPage();
        $page['meta']['robots'] = 'noindex';
        $page['meta']['title'] = $this->trans('Stop these e-mails', [], self::DOMAIN);

        return $page;
    }
}
