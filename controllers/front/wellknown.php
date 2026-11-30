<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Controller\Front\OAuthFrontController;
use Mintfull\MintyMcpServer\Http\HttpResponse;
use Mintfull\MintyMcpServer\OAuth\OAuthFactory;
use Mintfull\MintyMcpServer\OAuth\OAuthMetadata;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * OAuth discovery documents, routed (moduleRoutes) from {shop}/module/mintymcpserver/.well-known/...
 * and from the domain root /.well-known/... when the web server hands it to PrestaShop.
 */
class MintyMcpServerWellknownModuleFrontController extends OAuthFrontController
{
    protected function handle(OAuthFactory $factory, int $idShop): HttpResponse
    {
        if (!in_array($this->method(), ['GET', 'HEAD'], true)) {
            return $this->methodNotAllowed('GET');
        }

        $urls = $this->urls($idShop);
        $document = 'server' === Tools::getValue('document') ? 'server' : 'resource';
        $payload = 'server' === $document
            ? OAuthMetadata::authorizationServer($urls)
            : OAuthMetadata::protectedResource($urls, (string) Configuration::get('PS_SHOP_NAME', null, null, $idShop));

        if (!$factory->settings()->isEnabled($idShop) || !$factory->settings()->isOAuthEnabled($idShop)) {
            return HttpResponse::json(404, ['error' => 'not_found', 'error_description' => 'OAuth is switched off on this shop.'], self::JSON_HEADERS);
        }

        return HttpResponse::json(200, $payload, [
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
