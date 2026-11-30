<?php

declare(strict_types=1);

use Mintfull\MintyMcpServer\Controller\Front\OAuthFrontController;
use Mintfull\MintyMcpServer\Http\HttpResponse;
use Mintfull\MintyMcpServer\OAuth\OAuthFactory;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Dynamic client registration endpoint (RFC 7591): POST {shop}/module/mintymcpserver/register.
 */
class MintyMcpServerRegisterModuleFrontController extends OAuthFrontController
{
    private const MAX_BODY_BYTES = 16384;

    protected function handle(OAuthFactory $factory, int $idShop): HttpResponse
    {
        if ('POST' !== $this->method()) {
            return $this->methodNotAllowed('POST');
        }

        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return HttpResponse::json(413, ['error' => 'invalid_client_metadata', 'error_description' => 'Registration request too large.'], self::JSON_HEADERS);
        }
        $metadata = json_decode($body, true, 16);

        return HttpResponse::json(201, $factory->clientRegistrar()->register($metadata, $idShop, $this->clientIp()), self::JSON_HEADERS);
    }
}
