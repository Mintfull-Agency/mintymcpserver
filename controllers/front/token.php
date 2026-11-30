<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Controller\Front\OAuthFrontController;
use Mintfull\MintyMcpServer\Exception\OAuthException;
use Mintfull\MintyMcpServer\Http\HttpResponse;
use Mintfull\MintyMcpServer\OAuth\OAuthFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Token endpoint: POST {shop}/module/mintymcpserver/token (authorization_code and refresh_token grants).
 */
class MintyMcpServerTokenModuleFrontController extends OAuthFrontController
{
    protected function handle(OAuthFactory $factory, int $idShop): HttpResponse
    {
        if ('POST' !== $this->method()) {
            return $this->methodNotAllowed('POST');
        }

        try {
            return HttpResponse::json(
                200,
                $factory->tokenService()->exchange($this->postFields(), $this->header('Authorization'), $this->clientIp(), $idShop, $this->urls($idShop)),
                self::JSON_HEADERS
            );
        } catch (OAuthException $e) {
            $headers = self::JSON_HEADERS;
            if (401 === $e->httpStatus) {
                $headers['WWW-Authenticate'] = 'Basic realm="mintymcpserver"';
            }

            return HttpResponse::json($e->httpStatus, $e->toArray(), $headers);
        }
    }
}
