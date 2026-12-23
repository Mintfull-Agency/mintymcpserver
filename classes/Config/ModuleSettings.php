<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Config;

use Mintfull\MintyMcpServer\OAuth\LoginPageState;
use Mintfull\MintyMcpServer\OAuth\RedirectUriPolicy;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\IpMatcher;
use Mintfull\MintyMcpServer\Security\RightCatalog;
use Mintfull\MintyMcpServer\Security\RightInterface;

/**
 * Module settings, stored in ps_configuration and resolved per shop
 * (shop value, then shop group value, then global value).
 */
class ModuleSettings
{
    public const KEY_ENABLED = 'MINTYMCPSERVER_ENABLED';
    public const KEY_CAPABILITIES = 'MINTYMCPSERVER_CAPABILITIES';
    public const KEY_RATE_LIMIT = 'MINTYMCPSERVER_RATE_LIMIT';
    public const KEY_LOG_RETENTION_DAYS = 'MINTYMCPSERVER_LOG_RETENTION_DAYS';
    public const KEY_MAX_TOKEN_DAYS = 'MINTYMCPSERVER_MAX_TOKEN_DAYS';
    public const KEY_TRUSTED_PROXIES = 'MINTYMCPSERVER_TRUSTED_PROXIES';
    public const KEY_OAUTH_ENABLED = 'MINTYMCPSERVER_OAUTH_ENABLED';
    public const KEY_OAUTH_ALLOW_CLAUDE = 'MINTYMCPSERVER_OAUTH_ALLOW_CLAUDE';
    public const KEY_OAUTH_ALLOW_CHATGPT = 'MINTYMCPSERVER_OAUTH_ALLOW_CHATGPT';
    public const KEY_OAUTH_ALLOW_LOCAL = 'MINTYMCPSERVER_OAUTH_ALLOW_LOCAL';
    public const KEY_OAUTH_EXTRA_HOSTS = 'MINTYMCPSERVER_OAUTH_EXTRA_HOSTS';
    public const KEY_COMPACT_TOOLS = 'MINTYMCPSERVER_COMPACT_TOOLS';
    public const KEY_OAUTH_LOGIN_PAGE = 'MINTYMCPSERVER_OAUTH_LOGIN_PAGE';
    public const KEY_OAUTH_EMAIL_CODE = 'MINTYMCPSERVER_OAUTH_EMAIL_CODE';
    public const KEY_MAX_DISCOUNT_PERCENT = 'MINTYMCPSERVER_MAX_DISCOUNT_PERCENT';
    public const KEY_MAX_PRICE_CHANGE_PERCENT = 'MINTYMCPSERVER_MAX_PRICE_CHANGE_PERCENT';
    public const KEY_WRITE_CONFIRMATION = 'MINTYMCPSERVER_WRITE_CONFIRMATION';
    public const KEY_MESSAGES_DAILY_CAP = 'MINTYMCPSERVER_MESSAGES_DAILY_CAP';
    public const KEY_MESSAGES_COOLDOWN_DAYS = 'MINTYMCPSERVER_MESSAGES_COOLDOWN_DAYS';

    public const DEFAULT_RATE_LIMIT = 60;
    public const DEFAULT_LOG_RETENTION_DAYS = 90;
    public const DEFAULT_MAX_TOKEN_DAYS = 365;
    public const DEFAULT_MAX_DISCOUNT_PERCENT = 50;
    public const DEFAULT_MAX_PRICE_CHANGE_PERCENT = 50;
    /** A discount above 100 % means nothing; a price may be raised more than that. */
    public const MAX_DISCOUNT_PERCENT_BOUND = 100;
    public const MAX_PRICE_CHANGE_PERCENT_BOUND = 1000;
    /** Thank-you and goodwill e-mails a shop may send to customers in 24 hours. */
    public const DEFAULT_MESSAGES_DAILY_CAP = 50;
    public const MESSAGES_DAILY_CAP_BOUND = 500;
    /** Days before the same customer may get another thank-you or goodwill e-mail. */
    public const DEFAULT_MESSAGES_COOLDOWN_DAYS = 7;
    public const MESSAGES_COOLDOWN_DAYS_BOUND = 365;

    private const ALL_KEYS = [
        self::KEY_ENABLED,
        self::KEY_CAPABILITIES,
        self::KEY_RATE_LIMIT,
        self::KEY_LOG_RETENTION_DAYS,
        self::KEY_MAX_TOKEN_DAYS,
        self::KEY_TRUSTED_PROXIES,
        self::KEY_OAUTH_ENABLED,
        self::KEY_OAUTH_ALLOW_CLAUDE,
        self::KEY_OAUTH_ALLOW_CHATGPT,
        self::KEY_OAUTH_ALLOW_LOCAL,
        self::KEY_OAUTH_EXTRA_HOSTS,
        self::KEY_COMPACT_TOOLS,
        self::KEY_OAUTH_LOGIN_PAGE,
        self::KEY_OAUTH_EMAIL_CODE,
        self::KEY_MAX_DISCOUNT_PERCENT,
        self::KEY_MAX_PRICE_CHANGE_PERCENT,
        self::KEY_WRITE_CONFIRMATION,
        self::KEY_MESSAGES_DAILY_CAP,
        self::KEY_MESSAGES_COOLDOWN_DAYS,
    ];

    public function isEnabled(int $idShop): bool
    {
        return (bool) \Configuration::get(self::KEY_ENABLED, null, null, $idShop);
    }

    /**
     * Rights the administrator allows on this shop, built-in and module ones.
     * A right of a module uninstalled since is ignored.
     *
     * @return list<RightInterface>
     */
    public function allowedCapabilities(int $idShop): array
    {
        $raw = \Configuration::get(self::KEY_CAPABILITIES, null, null, $idShop);
        if (!is_string($raw) || '' === $raw) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? RightCatalog::resolve($decoded) : [];
    }

    /**
     * "Compact list of tools": tools/list shows the context tool and three tools that search and
     * run the others. The key is written on install only, so a shop that updates keeps the full list.
     */
    public function isCompactToolList(int $idShop): bool
    {
        return (bool) \Configuration::get(self::KEY_COMPACT_TOOLS, null, null, $idShop);
    }

    public function saveCompactToolList(bool $compact, ?int $idShopGroup, ?int $idShop): bool
    {
        return \Configuration::updateValue(self::KEY_COMPACT_TOOLS, $compact ? 1 : 0, false, $idShopGroup, $idShop);
    }

    /**
     * A write with dry_run=false needs the confirmation_token of its dry run (Mcp\Confirmation\WriteConfirmation).
     * A new installation turns it on (installDefaults()); a shop upgraded from a version before 2.1.0 keeps
     * it off until an administrator turns it on, like the compact list of tools. No stored value: off.
     */
    public function requiresWriteConfirmation(int $idShop): bool
    {
        return (bool) \Configuration::get(self::KEY_WRITE_CONFIRMATION, null, null, $idShop);
    }

    public function saveWriteConfirmation(bool $required, ?int $idShopGroup, ?int $idShop): bool
    {
        return \Configuration::updateValue(self::KEY_WRITE_CONFIRMATION, $required ? 1 : 0, false, $idShopGroup, $idShop);
    }

    /**
     * Upgrade to 2.1.0: stores "off" globally and for every shop, so that the clients and scripts of an
     * existing installation keep writing as before. An administrator turns it on in Settings.
     */
    public function keepWriteConfirmationOffAfterUpgrade(): bool
    {
        $result = \Configuration::updateValue(self::KEY_WRITE_CONFIRMATION, 0);
        foreach (\Shop::getShops(false, null, true) as $idShop) {
            $idShop = (int) $idShop;
            $result = \Configuration::updateValue(self::KEY_WRITE_CONFIRMATION, 0, false, (int) \Shop::getGroupFromShop($idShop, true), $idShop) && $result;
        }

        return $result;
    }

    /**
     * Maximum tools/call requests per token and per minute.
     */
    public function rateLimitPerMinute(int $idShop): int
    {
        $value = (int) \Configuration::get(self::KEY_RATE_LIMIT, null, null, $idShop);

        return $value > 0 ? $value : self::DEFAULT_RATE_LIMIT;
    }

    public function logRetentionDays(): int
    {
        $value = (int) \Configuration::getGlobalValue(self::KEY_LOG_RETENTION_DAYS);

        return $value > 0 ? $value : self::DEFAULT_LOG_RETENTION_DAYS;
    }

    /**
     * 0 means tokens may never expire.
     */
    public function maxTokenLifetimeDays(int $idShop): int
    {
        $value = \Configuration::get(self::KEY_MAX_TOKEN_DAYS, null, null, $idShop);

        return false === $value ? self::DEFAULT_MAX_TOKEN_DAYS : max(0, (int) $value);
    }

    /**
     * Reverse proxies (IPs or CIDR ranges) allowed to report the client address in X-Forwarded-For.
     * Global: the network topology is the same for every shop of the installation.
     *
     * @return list<string>
     */
    public function trustedProxies(): array
    {
        $rules = IpMatcher::parseList((string) \Configuration::getGlobalValue(self::KEY_TRUSTED_PROXIES));

        return array_values(array_filter($rules, [IpMatcher::class, 'isValidRule']));
    }

    /**
     * @param list<string> $rules already validated
     */
    public function saveTrustedProxies(array $rules): bool
    {
        return \Configuration::updateGlobalValue(self::KEY_TRUSTED_PROXIES, implode(',', $rules));
    }

    /**
     * "Connect with your back-office account" (OAuth) on this shop.
     */
    public function isOAuthEnabled(int $idShop): bool
    {
        $value = \Configuration::get(self::KEY_OAUTH_ENABLED, null, null, $idShop);

        return false === $value || (bool) $value;
    }

    /**
     * Claude on the web, desktop and mobile apps (redirects to claude.ai / claude.com). Global.
     */
    public function oauthAllowsClaude(): bool
    {
        $value = \Configuration::getGlobalValue(self::KEY_OAUTH_ALLOW_CLAUDE);

        return false === $value || (bool) $value;
    }

    /**
     * ChatGPT custom MCP connectors (redirects to chatgpt.com). Global. Off unless an administrator ticks it,
     * on new installations as on upgraded ones.
     */
    public function oauthAllowsChatGpt(): bool
    {
        return (bool) \Configuration::getGlobalValue(self::KEY_OAUTH_ALLOW_CHATGPT);
    }

    /**
     * Apps running on the employee's own computer (Claude Code, MCP bridges): loopback redirects. Global.
     */
    public function oauthAllowsLocalApps(): bool
    {
        $value = \Configuration::getGlobalValue(self::KEY_OAUTH_ALLOW_LOCAL);

        return false === $value || (bool) $value;
    }

    /**
     * Other HTTPS hosts an OAuth client may redirect to (another MCP client of the agency...). Global.
     *
     * @return list<string>
     */
    public function oauthExtraRedirectHosts(): array
    {
        return self::parseHosts((string) \Configuration::getGlobalValue(self::KEY_OAUTH_EXTRA_HOSTS));
    }

    /**
     * Before 1.2.4, allowing ChatGPT meant typing chatgpt.com in "Another application", which no longer has any effect:
     * ticks the ChatGPT box instead, so these connections keep working, and removes from the list every host that
     * has its own box (Settings refuse them now). Global.
     *
     * @return list<string> the hosts removed from "Another application"
     */
    public function moveNamedApplicationsOutOfExtraHosts(): array
    {
        $hosts = $this->oauthExtraRedirectHosts();
        $named = array_values(array_filter($hosts, static fn (string $host): bool => RedirectUriPolicy::isNamedApplicationHost($host)));
        if ([] === $named) {
            return [];
        }

        if ([] !== array_intersect($named, RedirectUriPolicy::CHATGPT_HOSTS)
            && !\Configuration::updateGlobalValue(self::KEY_OAUTH_ALLOW_CHATGPT, 1)
        ) {
            throw new \RuntimeException('The ChatGPT box could not be ticked.');
        }
        $others = array_values(array_diff($hosts, $named));
        if (!\Configuration::updateGlobalValue(self::KEY_OAUTH_EXTRA_HOSTS, implode(',', $others))) {
            throw new \RuntimeException('The list of other applications could not be saved.');
        }

        return $named;
    }

    /**
     * @param list<string> $extraHosts already validated
     */
    public function saveOAuth(bool $enabled, bool $allowClaude, bool $allowChatGpt, bool $allowLocal, array $extraHosts, ?int $idShopGroup, ?int $idShop): bool
    {
        $result = \Configuration::updateValue(self::KEY_OAUTH_ENABLED, $enabled ? 1 : 0, false, $idShopGroup, $idShop);
        $result = \Configuration::updateGlobalValue(self::KEY_OAUTH_ALLOW_CLAUDE, $allowClaude ? 1 : 0) && $result;
        $result = \Configuration::updateGlobalValue(self::KEY_OAUTH_ALLOW_CHATGPT, $allowChatGpt ? 1 : 0) && $result;
        $result = \Configuration::updateGlobalValue(self::KEY_OAUTH_ALLOW_LOCAL, $allowLocal ? 1 : 0) && $result;

        return \Configuration::updateGlobalValue(self::KEY_OAUTH_EXTRA_HOSTS, implode(',', $extraHosts)) && $result;
    }

    /**
     * Whether the OAuth login page answers on this shop (see LoginPageState). No stored value
     * (shop installed before the setting existed): always open.
     */
    public function loginPage(int $idShop): LoginPageState
    {
        return LoginPageState::fromStored(\Configuration::get(self::KEY_OAUTH_LOGIN_PAGE, null, null, $idShop));
    }

    public function saveLoginPage(LoginPageState $state, ?int $idShopGroup, ?int $idShop): bool
    {
        return \Configuration::updateValue(self::KEY_OAUTH_LOGIN_PAGE, $state->toStored(), false, $idShopGroup, $idShop);
    }

    /**
     * After the right password, a 6-digit code sent to the employee's e-mail is asked. On by default.
     */
    public function oauthRequiresEmailCode(int $idShop): bool
    {
        $value = \Configuration::get(self::KEY_OAUTH_EMAIL_CODE, null, null, $idShop);

        return false === $value || (bool) $value;
    }

    public function saveOAuthEmailCode(bool $required, ?int $idShopGroup, ?int $idShop): bool
    {
        return \Configuration::updateValue(self::KEY_OAUTH_EMAIL_CODE, $required ? 1 : 0, false, $idShopGroup, $idShop);
    }

    /**
     * Largest discount, in percent of the price, a tool may write without confirm_over_limit
     * (cart rules, specific prices, catalog price rules). 0 means no limit. No stored value (shop
     * installed or upgraded before the setting existed): the default.
     */
    public function maxDiscountPercent(int $idShop): int
    {
        return self::percentSetting(self::KEY_MAX_DISCOUNT_PERCENT, $idShop, self::DEFAULT_MAX_DISCOUNT_PERCENT, self::MAX_DISCOUNT_PERCENT_BOUND);
    }

    /**
     * Largest change, up or down and in percent of the former price, a tool may make to the price of a
     * product or a combination without confirm_over_limit. 0 means no limit. No stored value: the default.
     */
    public function maxPriceChangePercent(int $idShop): int
    {
        return self::percentSetting(self::KEY_MAX_PRICE_CHANGE_PERCENT, $idShop, self::DEFAULT_MAX_PRICE_CHANGE_PERCENT, self::MAX_PRICE_CHANGE_PERCENT_BOUND);
    }

    public function savePriceLimits(int $maxDiscountPercent, int $maxPriceChangePercent, ?int $idShopGroup, ?int $idShop): bool
    {
        $result = \Configuration::updateValue(
            self::KEY_MAX_DISCOUNT_PERCENT,
            max(0, min(self::MAX_DISCOUNT_PERCENT_BOUND, $maxDiscountPercent)),
            false,
            $idShopGroup,
            $idShop
        );

        return \Configuration::updateValue(
            self::KEY_MAX_PRICE_CHANGE_PERCENT,
            max(0, min(self::MAX_PRICE_CHANGE_PERCENT_BOUND, $maxPriceChangePercent)),
            false,
            $idShopGroup,
            $idShop
        ) && $result;
    }

    /**
     * Thank-you and goodwill e-mails (customer_message_send) the shop may send in 24 hours, test
     * e-mails excluded. 0 stops them. No stored value (installed or upgraded before the setting
     * existed): the default. The shop mail server is not made for bulk sending: past this, it is a
     * campaign for the shop's e-mailing tool.
     */
    public function messagesDailyCap(int $idShop): int
    {
        return self::boundedSetting(self::KEY_MESSAGES_DAILY_CAP, $idShop, self::DEFAULT_MESSAGES_DAILY_CAP, 0, self::MESSAGES_DAILY_CAP_BOUND);
    }

    /**
     * Days before the same customer may get another thank-you or goodwill e-mail. 0: no delay.
     */
    public function messagesCooldownDays(int $idShop): int
    {
        return self::boundedSetting(self::KEY_MESSAGES_COOLDOWN_DAYS, $idShop, self::DEFAULT_MESSAGES_COOLDOWN_DAYS, 0, self::MESSAGES_COOLDOWN_DAYS_BOUND);
    }

    public function saveMessageLimits(int $dailyCap, int $cooldownDays, ?int $idShopGroup, ?int $idShop): bool
    {
        $result = \Configuration::updateValue(
            self::KEY_MESSAGES_DAILY_CAP,
            max(0, min(self::MESSAGES_DAILY_CAP_BOUND, $dailyCap)),
            false,
            $idShopGroup,
            $idShop
        );

        return \Configuration::updateValue(
            self::KEY_MESSAGES_COOLDOWN_DAYS,
            max(0, min(self::MESSAGES_COOLDOWN_DAYS_BOUND, $cooldownDays)),
            false,
            $idShopGroup,
            $idShop
        ) && $result;
    }

    /**
     * A limit typed in the Settings form (a percent, or the limits of the e-mails to customers): a
     * whole number from 0 to $bound, spaces around allowed.
     * null for anything else (empty, decimal, text, out of range): the form refuses it rather than
     * saving 0, which would switch the limit off.
     */
    public static function parsePercentLimit(mixed $raw, int $bound): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || 1 !== preg_match('/^\d{1,4}$/', trim($raw))) {
            return null;
        }
        $value = (int) trim($raw);

        return $value <= $bound ? $value : null;
    }

    private static function percentSetting(string $key, int $idShop, int $default, int $bound): int
    {
        $value = \Configuration::get($key, null, null, $idShop);
        if (false === $value || null === $value || '' === $value || !is_numeric($value)) {
            return $default;
        }

        return max(0, min($bound, (int) $value));
    }

    /**
     * @return list<string> lower-cased host names, invalid entries dropped
     */
    public static function parseHosts(string $raw): array
    {
        $hosts = [];
        foreach (preg_split('/[\s,;]+/', strtolower($raw)) ?: [] as $host) {
            if (self::isValidHost($host)) {
                $hosts[$host] = $host;
            }
        }

        return array_values($hosts);
    }

    public static function isValidHost(string $host): bool
    {
        return 1 === preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host);
    }

    /**
     * @param list<RightInterface> $capabilities
     */
    public function save(
        bool $enabled,
        array $capabilities,
        int $rateLimit,
        int $logRetentionDays,
        int $maxTokenDays,
        ?int $idShopGroup,
        ?int $idShop,
    ): bool {
        $result = \Configuration::updateValue(self::KEY_ENABLED, $enabled ? 1 : 0, false, $idShopGroup, $idShop);
        $result = \Configuration::updateValue(
            self::KEY_CAPABILITIES,
            (string) json_encode(RightCatalog::ids($capabilities)),
            false,
            $idShopGroup,
            $idShop
        ) && $result;
        $result = \Configuration::updateValue(self::KEY_RATE_LIMIT, max(1, $rateLimit), false, $idShopGroup, $idShop) && $result;
        $result = \Configuration::updateValue(self::KEY_MAX_TOKEN_DAYS, max(0, $maxTokenDays), false, $idShopGroup, $idShop) && $result;

        // The audit log is a single table: its retention is global.
        return \Configuration::updateGlobalValue(self::KEY_LOG_RETENTION_DAYS, max(1, $logRetentionDays)) && $result;
    }

    public function installDefaults(): bool
    {
        return $this->save(
            true,
            Capability::defaults(),
            self::DEFAULT_RATE_LIMIT,
            self::DEFAULT_LOG_RETENTION_DAYS,
            self::DEFAULT_MAX_TOKEN_DAYS,
            null,
            null
        ) && $this->saveOAuth(true, true, false, true, [], null, null)
            && $this->saveCompactToolList(true, null, null)
            // A new installation starts with the login page closed and the e-mail code asked.
            && $this->saveLoginPage(LoginPageState::closed(), null, null)
            && $this->saveOAuthEmailCode(true, null, null)
            && $this->savePriceLimits(self::DEFAULT_MAX_DISCOUNT_PERCENT, self::DEFAULT_MAX_PRICE_CHANGE_PERCENT, null, null)
            && $this->saveWriteConfirmation(true, null, null);
    }

    private static function boundedSetting(string $key, int $idShop, int $default, int $min, int $max): int
    {
        $value = \Configuration::get($key, null, null, $idShop);
        if (false === $value || null === $value || '' === $value || !is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    public function uninstall(): bool
    {
        $result = true;
        foreach (self::ALL_KEYS as $key) {
            $result = \Configuration::deleteByName($key) && $result;
        }

        return $result;
    }
}
