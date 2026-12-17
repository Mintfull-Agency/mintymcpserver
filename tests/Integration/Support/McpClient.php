<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Integration\Support;

/**
 * Minimal MCP client for the integration tests: one JSON-RPC request per call, over curl.
 *
 * The tests run in a container of the test network, where the shop is not reachable on the URL it
 * answers to (PS_DOMAIN, localhost:<port>): $connectTo ("localhost:<port>:<shop container>:80")
 * sends the request to the shop container while keeping that URL and its Host header, so that
 * PrestaShop does not redirect it.
 */
final class McpClient
{
    private const PROTOCOL_VERSION = '2025-06-18';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $key,
        private readonly ?string $connectTo = null,
    ) {
    }

    /**
     * Sends one JSON-RPC request to the MCP endpoint and returns the decoded answer.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException when the shop does not answer, or not with JSON (a PHP fatal error
     *                           page, a gateway error...): the start of the body is in the message
     */
    public function post(string $method, array $params, int $timeout = 120): array
    {
        $curl = curl_init(rtrim($this->baseUrl, '/') . '/module/mintymcpserver/mcp');
        if (false === $curl) {
            throw new \RuntimeException('curl_init failed');
        }
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(
                ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => self::object($params)],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
            ),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->key,
                'Content-Type: application/json',
                'Accept: application/json, text/event-stream',
                'MCP-Protocol-Version: ' . self::PROTOCOL_VERSION,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
        ];
        if (null !== $this->connectTo) {
            $options[CURLOPT_CONNECT_TO] = [$this->connectTo];
        }
        curl_setopt_array($curl, $options);
        $body = curl_exec($curl);
        if (!is_string($body)) {
            throw new \RuntimeException(sprintf('%s: no answer: %s', $method, curl_error($curl)));
        }
        try {
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException(sprintf('not JSON: %s', var_export(substr($body, 0, 300), true)));
        }
        if (!is_array($data)) {
            throw new \RuntimeException(sprintf('not a JSON-RPC answer: %s', substr($body, 0, 300)));
        }

        return $data;
    }

    /**
     * The text blocks of a tool result, joined.
     *
     * @param array<string, mixed> $result
     */
    public static function text(array $result): string
    {
        $texts = [];
        foreach ((array) ($result['content'] ?? []) as $block) {
            $texts[] = (string) ($block['text'] ?? '');
        }

        return implode(' ', $texts);
    }

    /**
     * True when a tool error is a crash of PrestaShop or the module (error code internal_error, or a
     * "(reference ...)" in the text), not a refusal the tool meant. Both are checked, so that
     * rewording one of them is not enough to hide a failure.
     *
     * @param array<string, mixed> $result
     */
    public static function isInternal(array $result, string $text): bool
    {
        $structured = $result['structuredContent'] ?? null;
        $error = is_array($structured) && is_array($structured['error'] ?? null) ? $structured['error'] : [];

        return 'internal_error' === ($error['code'] ?? null) || 1 === preg_match('/\(reference [0-9a-f]+\)/', $text);
    }

    /**
     * Parameters as a JSON object: an empty PHP array would be encoded as a list.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>|\stdClass
     */
    public static function object(array $params): array|\stdClass
    {
        return [] === $params ? new \stdClass() : $params;
    }
}
