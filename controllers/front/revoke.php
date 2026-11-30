<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Controller\Front\OAuthFrontController;
use Mintfull\MintyMcpServer\Http\HttpResponse;
use Mintfull\MintyMcpServer\OAuth\OAuthFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Token revocation endpoint (RFC 7009): POST {shop}/module/mintymcpserver/revoke.
 */
class MintyMcpServerRevokeModuleFrontController extends OAuthFrontController
{
    protected function handle(OAuthFactory $factory, int $idShop): HttpResponse
    {
        if ('POST' !== $this->method()) {
            return $this->methodNotAllowed('POST');
        }

        $factory->tokenService()->revoke($this->postFields(), $this->header('Authorization'), $this->clientIp(), $idShop);

        return new HttpResponse(200, self::JSON_HEADERS);
    }
}
