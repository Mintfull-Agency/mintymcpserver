<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Http\HttpRequest;
use Mintfull\MintyMcpServer\Http\HttpResponse;
use Mintfull\MintyMcpServer\Http\McpHttpHandler;
use Mintfull\MintyMcpServer\Http\OutputGuard;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\McpServer;
use Mintfull\MintyMcpServer\McpServerFactory;
use Mintfull\MintyMcpServer\OAuth\OAuthUrls;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * MCP endpoint: /module/mintymcpserver/mcp (or index.php?fc=module&module=mintymcpserver&controller=mcp).
 *
 * This is an API, not a storefront page: FrontController::init() and initContent() are skipped
 * on purpose (no visitor cookie or cart, no cart rule automation, no geolocation, no maintenance
 * page, no theme rendering). config.inc.php has already set the shop, language and link.
 */
class MintyMcpServerMcpModuleFrontController extends ModuleFrontController
{
    /** @var MintyMcpServer */
    public $module;

    public function __construct()
    {
        parent::__construct();
        $this->ajax = true;
        $this->content_only = true;
        $this->display_header = false;
        $this->display_footer = false;
    }

    public function init(): void
    {
        // Whatever another component prints from here on stays out of the JSON answer.
        OutputGuard::start();
        // Base Controller::init() only (container, locale): see the class comment.
        Controller::init();

        $this->context->cookie->disallowWriting();
        if (!Validate::isLoadedObject($this->context->currency)) {
            $this->context->currency = Currency::getDefaultCurrency();
        }
    }

    public function initContent(): void
    {
    }

    public function displayAjax(): void
    {
        // PrestaShop raises serialize_precision: restore the shortest float representation (23.9, not 23.899999999999999).
        ini_set('serialize_precision', '-1');

        try {
            $handler = McpServerFactory::createHttpHandler((string) $this->module->version);
            $request = HttpRequest::fromGlobals(McpServerFactory::clientIp(), McpHttpHandler::MAX_BODY_BYTES);
            $shop = $this->context->shop;
            $response = $handler->handle(
                $request,
                (int) $shop->id,
                [(string) $shop->domain, (string) $shop->domain_ssl],
                OAuthUrls::forShop((int) $shop->id)->resourceMetadata()
            );
        } catch (Throwable $e) {
            (new ModuleLogger())->error('MCP endpoint failure: ' . $e->getMessage(), [
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            $response = HttpResponse::json(500, McpServer::error(
                null,
                -32603,
                'The shop could not process the request. How to fix: retry in a moment; if it persists, the shop administrator will find the error in Advanced Parameters > Logs.'
            ));
        }

        $this->emit($response);
    }

    private function emit(HttpResponse $response): void
    {
        // Drop anything printed before (notices, hooks, stray blank lines): the body must be pure JSON.
        OutputGuard::discard();

        http_response_code($response->status);
        foreach ($response->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo $response->body;
    }
}
