<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewRenderer;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewStore;
use Mintfull\MintyMcpServer\Repository\TokenRepository;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Preview of a PrettyBlocks zone made by pb_preview:
 * index.php?fc=module&module=mintymcpserver&controller=preview&key=<48 hex>.
 *
 * A storefront page of the shop theme that renders the draft zone between the header and the
 * footer. Nothing of the shop is changed. The link is the only key: it lasts one hour, works on
 * the shop it was made for and dies with the connection that asked for it. Every failure reads
 * the same, so that a link cannot be probed.
 */
class MintyMcpServerPreviewModuleFrontController extends ModuleFrontController
{
    /** @var MintyMcpServer */
    public $module;

    public function initContent(): void
    {
        parent::initContent();

        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');

        $status = 'missing';
        $html = '';
        $draft = null;
        try {
            $idShop = (int) $this->context->shop->id;
            $draft = (new PreviewStore())->find((string) Tools::getValue('key'), $idShop);
            if (null !== $draft) {
                $token = (new TokenRepository(Db::getInstance()))->findById($draft['id_token']);
                if (null === $token || !$token->isUsable(new DateTimeImmutable()) || $token->idShop !== $idShop) {
                    $draft = null;
                }
            }
            if (null !== $draft) {
                $prettyBlocks = Module::getInstanceByName('prettyblocks');
                if (!$prettyBlocks instanceof Module || !$prettyBlocks->active || !PreviewRenderer::isSupported()) {
                    $status = 'unsupported';
                } else {
                    $html = (new PreviewRenderer())->render($prettyBlocks, $this->context, $draft['zone'], $draft['blocks'], $draft['id_lang'], $idShop);
                    $status = 'ok';
                }
            }
        } catch (Throwable $e) {
            $status = 'error';
            (new ModuleLogger())->error('PrettyBlocks preview failure: ' . $e->getMessage(), [
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
        }
        if ('ok' !== $status) {
            http_response_code('missing' === $status ? 404 : 500);
        }

        $this->context->smarty->assign('mintymcp_preview', [
            'status' => $status,
            'html' => $html,
            'zone' => null === $draft ? '' : $draft['zone'],
            'expires_at' => null === $draft ? '' : Tools::displayDate($draft['expires_at']->format('Y-m-d H:i:s'), true),
        ]);
        $this->setTemplate('module:mintymcpserver/views/templates/front/preview.tpl');
    }

    public function getTemplateVarPage(): array
    {
        $page = parent::getTemplateVarPage();
        $page['meta']['robots'] = 'noindex,nofollow';
        $page['meta']['title'] = $this->trans('Preview of a change', [], 'Modules.Mintymcpserver.Shop');

        return $page;
    }
}
