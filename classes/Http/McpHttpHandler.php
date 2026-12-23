<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Http;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Exception\AuthenticationException;
use Mintfull\MintyMcpServer\Exception\JsonRpcException;
use Mintfull\MintyMcpServer\Export\ExportStore;
use Mintfull\MintyMcpServer\History\ChangeStore;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Mcp\McpServer;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\TokenAuthenticator;

/**
 * MCP "Streamable HTTP" transport, stateless flavour: every POST carries one JSON-RPC
 * message (or a batch) and gets a plain JSON response. No SSE stream, no session.
 */
final class McpHttpHandler
{
    public const MAX_BODY_BYTES = 1048576;
    public const MAX_BATCH_SIZE = 50;

    /**
     * @param \Closure(AuthContext): McpServer $serverFactory built after authentication
     *                                                         (tool registration depends on the shop)
     */
    public function __construct(
        private readonly TokenAuthenticator $authenticator,
        private readonly \Closure $serverFactory,
        private readonly AuditLogRepository $auditLog,
        private readonly ModuleSettings $settings,
        private readonly ModuleLogger $logger,
        private readonly ChangeStore $changes,
        private readonly ExportStore $exports,
    ) {
    }

    /**
     * @param list<string> $shopDomains configured shop domains (domain and domain_ssl), never the request Host header
     * @param string|null $resourceMetadataUrl OAuth protected resource metadata (RFC 9728), announced on 401
     */
    public function handle(HttpRequest $request, int $idShop, array $shopDomains, ?string $resourceMetadataUrl = null): HttpResponse
    {
        $securityHeaders = [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ('OPTIONS' === $request->method) {
            return new HttpResponse(204, ['Allow' => 'POST, OPTIONS'] + $securityHeaders);
        }
        if ('POST' !== $request->method) {
            // No server-initiated SSE stream and no session to delete: 405 per the MCP specification.
            return new HttpResponse(405, ['Allow' => 'POST, OPTIONS'] + $securityHeaders);
        }

        // DNS rebinding protection: browsers always send an Origin header, MCP clients usually do not.
        // Compared with the configured shop domains: the Host header is attacker-controlled under rebinding.
        $origin = $request->header('origin');
        if (null !== $origin && '' !== $origin && !self::isAllowedOrigin($origin, $shopDomains)) {
            return HttpResponse::json(403, McpServer::error(null, JsonRpcException::INVALID_REQUEST, 'Origin not allowed.'), $securityHeaders);
        }

        try {
            $context = $this->authenticator->authenticate($request->header('authorization'), $request->clientIp, $idShop);
        } catch (AuthenticationException $e) {
            return $this->authenticationFailure($e, $idShop, $request->clientIp, $securityHeaders, $resourceMetadataUrl);
        }

        $protocolVersion = $request->header('mcp-protocol-version');
        if (null !== $protocolVersion && !in_array($protocolVersion, McpServer::SUPPORTED_PROTOCOL_VERSIONS, true)) {
            return HttpResponse::json(400, McpServer::error(
                null,
                JsonRpcException::INVALID_REQUEST,
                sprintf('Unsupported MCP protocol version %s. Supported: %s.', $protocolVersion, implode(', ', McpServer::SUPPORTED_PROTOCOL_VERSIONS))
            ), $securityHeaders);
        }

        $contentType = (string) $request->header('content-type');
        if (!str_contains(strtolower($contentType), 'application/json')) {
            return HttpResponse::json(415, McpServer::error(null, JsonRpcException::INVALID_REQUEST, 'Content-Type must be application/json.'), $securityHeaders);
        }

        if (strlen($request->body) > self::MAX_BODY_BYTES) {
            return HttpResponse::json(413, McpServer::error(null, JsonRpcException::INVALID_REQUEST, 'Request body too large.'), $securityHeaders);
        }

        $payload = json_decode($request->body, true, 64);
        if (JSON_ERROR_NONE !== json_last_error()) {
            return HttpResponse::json(400, McpServer::error(null, JsonRpcException::PARSE_ERROR, 'Parse error: invalid JSON.'), $securityHeaders);
        }

        $server = ($this->serverFactory)($context);

        if (is_array($payload) && array_is_list($payload)) {
            if ([] === $payload) {
                return HttpResponse::json(400, McpServer::error(null, JsonRpcException::INVALID_REQUEST, 'Empty batch.'), $securityHeaders);
            }
            if (count($payload) > self::MAX_BATCH_SIZE) {
                return HttpResponse::json(400, McpServer::error(
                    null,
                    JsonRpcException::INVALID_REQUEST,
                    sprintf('Batch too large: %d messages maximum.', self::MAX_BATCH_SIZE)
                ), $securityHeaders);
            }
            $responses = [];
            foreach ($payload as $message) {
                $response = $server->handleMessage($message, $context);
                if (null !== $response) {
                    $responses[] = $response;
                }
            }
            $result = [] === $responses ? null : $responses;
        } else {
            $result = $server->handleMessage($payload, $context);
        }

        $this->maybePurge();

        if (null === $result) {
            return new HttpResponse(202, $securityHeaders);
        }

        return HttpResponse::json(200, $result, $securityHeaders);
    }

    /**
     * @param array<string, string> $headers
     */
    private function authenticationFailure(AuthenticationException $e, int $idShop, string $clientIp, array $headers, ?string $resourceMetadataUrl): HttpResponse
    {
        if (null !== $e->idToken) {
            $this->auditLog->add(new AuditEntry(
                $e->idToken,
                $e->idEmployee,
                $idShop,
                '(authentication)',
                AuditEntry::STATUS_DENIED,
                $e->getMessage(),
                null,
                0,
                $clientIp
            ));
        }

        if (401 === $e->httpStatus) {
            $headers['WWW-Authenticate'] = self::wwwAuthenticate($e, $resourceMetadataUrl);
        }

        $error = McpServer::error(null, -32001, $e->getMessage() . (null === $e->hint ? '' : ' How to fix: ' . $e->hint));
        if (null !== $e->hint) {
            $error['error']['data'] = ['how_to_fix' => $e->hint];
        }
        $this->logger->info('MCP connection refused: ' . $e->getMessage(), ['id_token' => $e->idToken, 'ip' => $clientIp]);

        return HttpResponse::json($e->httpStatus, $error, $headers);
    }

    /**
     * RFC 6750 challenge. resource_metadata (RFC 9728) is how MCP clients discover the OAuth login;
     * without credentials there is no error code, so the client starts the authorization flow.
     */
    public static function wwwAuthenticate(AuthenticationException $e, ?string $resourceMetadataUrl): string
    {
        $parts = ['realm="mintymcpserver"'];
        if (!$e->credentialsMissing) {
            $parts[] = 'error="invalid_token"';
            $parts[] = sprintf('error_description="%s"', addcslashes($e->getMessage(), '"\\'));
        }
        if (null !== $resourceMetadataUrl) {
            $parts[] = sprintf('resource_metadata="%s"', addcslashes($resourceMetadataUrl, '"\\'));
        }

        return 'Bearer ' . implode(', ', $parts);
    }

    /**
     * @param list<string> $shopDomains
     */
    public static function isAllowedOrigin(string $origin, array $shopDomains): bool
    {
        $originHost = parse_url($origin, PHP_URL_HOST);
        if (!is_string($originHost) || '' === $originHost) {
            return false;
        }

        foreach ($shopDomains as $domain) {
            $host = strtolower((string) preg_replace('/:\d+$/', '', trim($domain)));
            if ('' !== $host && strtolower($originHost) === $host) {
                return true;
            }
        }

        return false;
    }

    /**
     * Retention without waiting for a write or for a back-office visit.
     */
    private function maybePurge(): void
    {
        if (1 === random_int(1, 200)) {
            $this->purge();
        }
    }

    /**
     * Deletes what is past its retention: audit log, log files, history, expired export archives.
     */
    public function purge(): void
    {
        $purges = [
            'expired exports' => fn () => $this->exports->purgeExpired(),
            'audit log' => fn () => $this->auditLog->purgeOlderThan($this->settings->logRetentionDays()),
            'log files' => fn () => ModuleLogger::purgeFiles($this->settings->logRetentionDays()),
            'history' => fn () => $this->changes->purgeOld(),
        ];
        foreach ($purges as $what => $purge) {
            // The request has been handled: a failed purge must not turn its answer into an error, nor skip the next ones.
            try {
                $purge();
            } catch (\Throwable $e) {
                $this->logger->error(sprintf('Purge failed (%s): %s', $what, $e->getMessage()));
            }
        }
    }
}
