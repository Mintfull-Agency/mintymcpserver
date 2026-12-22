<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewAccess;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewRenderer;
use Mintfull\MintyMcpServer\PrettyBlocks\PreviewStore;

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
 *
 * The scripts of the theme (analytics, chat...) read the address of the page: the key is moved to a
 * cookie they cannot read, and the page is shown at an address that only names the draft (draft=<16 hex>).
 */
class MintyMcpServerPreviewModuleFrontController extends ModuleFrontController
{
    private const COOKIE_PREFIX = 'mintymcp_preview_';

    /** @var MintyMcpServer */
    public $module;

    /** Whether reading the draft failed, as opposed to finding none. */
    private bool $failed = false;

    public function init(): void
    {
        parent::init();

        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');

        $key = Tools::getValue('key');
        $draft = is_string($key) ? $this->openDraft($key) : null;
        if (null !== $draft && !headers_sent()) {
            $this->moveKeyToCookie($key, $draft['id_lang'], $draft['expires_at']);
        }
    }

    public function initContent(): void
    {
        parent::initContent();

        $status = 'missing';
        $html = '';
        $draft = $this->openDraft($this->keyFromCookie());
        try {
            if (null !== $draft) {
                $prettyBlocks = Module::getInstanceByName('prettyblocks');
                if (!$prettyBlocks instanceof Module || !$prettyBlocks->active || !PreviewRenderer::isSupported()) {
                    $status = 'unsupported';
                } else {
                    $html = (new PreviewRenderer())->render($prettyBlocks, $this->context, $draft['zone'], $draft['blocks'], $draft['id_lang'], $draft['id_shop']);
                    $status = 'ok';
                }
            }
        } catch (Throwable $e) {
            $this->fail($e);
        }
        if ($this->failed) {
            $status = 'error';
        }
        if ('ok' !== $status) {
            http_response_code(['missing' => 404, 'unsupported' => 501, 'error' => 500][$status]);
        }

        $this->context->smarty->assign('mintymcp_preview', [
            'status' => $status,
            'html' => $html,
            'zone' => null === $draft ? '' : $draft['zone'],
            'expires_at' => null === $draft ? '' : Tools::displayDate($draft['expires_at']->format('Y-m-d H:i:s'), true),
        ]);
        $this->setTemplate('module:mintymcpserver/views/templates/front/preview.tpl');
    }

    /**
     * @return array{id_shop: int, id_lang: int, id_token: int, zone: string, blocks: list<array<string, mixed>>, expires_at: DateTimeImmutable}|null
     */
    private function openDraft(string $key): ?array
    {
        if ('' === $key) {
            return null;
        }
        try {
            return PreviewAccess::create(Db::getInstance(), new ModuleLogger())->open($key, (int) $this->context->shop->id);
        } catch (Throwable $e) {
            $this->fail($e);

            return null;
        }
    }

    private function fail(Throwable $e): void
    {
        $this->failed = true;
        (new ModuleLogger())->error('PrettyBlocks preview failure: ' . $e->getMessage(), [
            'file' => $e->getFile() . ':' . $e->getLine(),
        ]);
    }

    /**
     * One cookie per draft, so that several previews can be open at once.
     */
    private function moveKeyToCookie(string $key, int $idLang, DateTimeImmutable $expiresAt): void
    {
        $reference = PreviewStore::reference($key);
        $url = $this->context->link->getModuleLink('mintymcpserver', 'preview', ['draft' => $reference], true, $idLang, (int) $this->context->shop->id);
        $path = parse_url($url, PHP_URL_PATH);
        setcookie(self::COOKIE_PREFIX . $reference, $key, [
            'expires' => $expiresAt->getTimestamp(),
            'path' => is_string($path) ? $path : '/',
            'secure' => Tools::usingSecureMode(),
            'httponly' => true,
            // Not Strict: the link is opened from another site (the AI assistant).
            'samesite' => 'Lax',
        ]);
        Tools::redirect($url);
    }

    private function keyFromCookie(): string
    {
        $reference = Tools::getValue('draft');
        if (!is_string($reference) || 1 !== preg_match('~^[a-f0-9]{16}$~', $reference)) {
            return '';
        }
        $key = $_COOKIE[self::COOKIE_PREFIX . $reference] ?? '';

        return is_string($key) ? $key : '';
    }

    public function getTemplateVarPage(): array
    {
        $page = parent::getTemplateVarPage();
        $page['meta']['robots'] = 'noindex,nofollow';
        $page['meta']['title'] = $this->trans('Preview of a change', [], 'Modules.Mintymcpserver.Shop');

        return $page;
    }
}
