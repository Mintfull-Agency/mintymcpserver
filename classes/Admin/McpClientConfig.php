<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Admin;

/**
 * What the Connections pages give to paste in an MCP client (Claude Code, Claude Desktop, Codex):
 * the name of the shop server and the Codex configuration block.
 */
final class McpClientConfig
{
    public const FALLBACK_NAME = 'prestashop';

    /** Letters that Unicode decomposition does not turn into a base letter plus accents. */
    private const LETTERS = ['æ' => 'ae', 'œ' => 'oe', 'ß' => 'ss', 'ø' => 'o', 'đ' => 'd', 'ð' => 'd', 'ł' => 'l', 'þ' => 'th', 'ı' => 'i'];

    /**
     * Name of the shop server in the client configuration: ASCII letters, digits, "-" and "_" only,
     * because Codex refuses other characters and the name is a bare key of its config.toml. When another
     * shop of the installation gets the same name, the shop id is appended: two servers with one name
     * replace each other in the client, and make config.toml invalid.
     *
     * @param array<int, string> $shopNames name of every shop of the installation (PS_SHOP_NAME), by shop id
     */
    public static function serverName(int $idShop, array $shopNames): string
    {
        $name = self::slug($shopNames[$idShop] ?? '');
        foreach ($shopNames as $id => $other) {
            if ($id !== $idShop && self::slug($other) === $name) {
                return $name . '-' . $idShop;
            }
        }

        return $name;
    }

    /**
     * Shop name reduced to ASCII: accents removed, other characters turned into "-". A name with no
     * Latin letter or digit at all gives "prestashop".
     */
    public static function slug(string $shopName): string
    {
        $text = mb_strtolower($shopName, 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
            $text = is_string($decomposed) ? (string) preg_replace('/\p{Mn}+/u', '', $decomposed) : $text;
        }
        $text = strtr($text, self::LETTERS);

        return trim((string) preg_replace('/[^a-z0-9_]+/', '-', $text), '-_') ?: self::FALLBACK_NAME;
    }

    /**
     * Block for ~/.codex/config.toml, shared by the Codex app, CLI and IDE extension. The key goes in a
     * static header: a bearer_token_env_var would need a variable set before the app starts.
     *
     * @param string $serverName a name from serverName(), safe as a bare TOML key
     */
    public static function codexConfig(string $serverName, string $endpoint, string $authorization): string
    {
        return sprintf(
            "[mcp_servers.%s]\nurl = %s\nhttp_headers = { \"Authorization\" = %s }",
            $serverName,
            self::tomlString($endpoint),
            self::tomlString($authorization)
        );
    }

    /**
     * TOML basic string: quotes, backslashes and control characters escaped, as the TOML 1.0 spec asks.
     */
    public static function tomlString(string $value): string
    {
        $escaped = preg_replace_callback(
            '/["\\\\\x00-\x1F\x7F]/',
            static fn (array $match): string => match ($match[0]) {
                '"' => '\\"',
                '\\' => '\\\\',
                "\t" => '\\t',
                "\n" => '\\n',
                "\r" => '\\r',
                default => sprintf('\\u%04X', ord($match[0])),
            },
            $value
        );

        return '"' . $escaped . '"';
    }
}
