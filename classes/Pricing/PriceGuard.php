<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Pricing;

use Mintfull\MintyMcpServer\Config\ModuleSettings;
use Mintfull\MintyMcpServer\Dto\AuditEntry;
use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Repository\AuditLogRepository;

/**
 * Business limits of the shop on prices, shared by every tool that writes a discount or a price:
 * "Maximum discount (%)" (cart rules, specific prices, catalog price rules) and "Maximum price
 * change (%)" (price of a product, impact of a combination). Both are read for the shop of the
 * call; 0 switches a limit off. A write for every shop (id_shop 0), or for several shops, gets the
 * lowest limit among them (no limit only when every shop has none).
 *
 * A write above a limit is refused unless the call passes confirm_over_limit true, once the user
 * has confirmed; such a write is then recorded in the audit log (event pricing.over_limit) before
 * anything is saved. A discount that cannot be measured but may be large (see unmeasured()) needs
 * the same confirmation. A price change from a former price of 0 has no ratio: it is not refused.
 */
final class PriceGuard
{
    public const CONFIRM_ARGUMENT = 'confirm_over_limit';
    /** The "tool" column of the audit log row written when a limit is overridden. */
    public const AUDIT_EVENT = 'pricing.over_limit';
    /** id_shop of a write for every shop. */
    public const ALL_SHOPS = 0;
    /** Ends every "call again with confirm_over_limit": the token of a dry run made without it would be refused. */
    public const CONFIRM_FIRST_SIMULATE = 'When the tool offers dry_run and the shop asks for a confirmation_token, run the dry run again with '
        . 'confirm_over_limit true first: a token only covers the exact arguments of its own dry run.';
    public const SETTINGS_PATH = 'Advanced Parameters > MCP server > Settings';
    public const SCHEMA_DESCRIPTION = 'true: write even above the business limits of the shop ("Maximum discount (%)" and "Maximum price '
        . 'change (%)" in the module Settings), only after the user has confirmed the value; the override is recorded in the audit log. '
        . 'Default false: such a write is refused with the value and the limit.';

    /** Breaches named in an error message or an audit row before the rest is only counted. */
    private const SHOWN = 5;
    private const AUDITED = 20;
    private const EPSILON = 0.000001;

    /** @var \Closure(): list<int> */
    private readonly \Closure $allShopIds;

    /**
     * @param (\Closure(): list<int>)|null $allShopIds the ids of every shop; default: \Shop::getShops()
     */
    public function __construct(
        private readonly ModuleSettings $settings,
        private readonly AuditLogRepository $auditLog,
        private readonly ModuleLogger $logger,
        ?\Closure $allShopIds = null,
    ) {
        $this->allShopIds = $allShopIds ?? static fn (): array => array_values(array_map('intval', \Shop::getShops(false, null, true)));
    }

    public static function create(\Db $db, ModuleLogger $logger): self
    {
        return new self(new ModuleSettings(), new AuditLogRepository($db, $logger), $logger);
    }

    /**
     * @return array<string, mixed> the JSON schema of the confirm_over_limit argument
     */
    public static function schema(): array
    {
        return ['type' => 'boolean', 'description' => self::SCHEMA_DESCRIPTION];
    }

    /**
     * A discount of $percent % of the price, measured against "Maximum discount (%)" of the shop
     * (self::ALL_SHOPS or a list of shops: the lowest limit among them). null: no discount to
     * measure (use unmeasured() when one exists but cannot be measured).
     *
     * @param int|list<int> $shops
     */
    public function discount(int|array $shops, string $subject, ?float $percent): ?LimitBreach
    {
        $limit = $this->discountLimit($shops);
        if (null === $percent || !self::exceeds($percent, $limit)) {
            return null;
        }

        return new LimitBreach(LimitBreach::DISCOUNT, $subject, $percent, $limit);
    }

    /**
     * A discount that exists but cannot be measured against a price (no price to compare it with):
     * it needs confirm_over_limit whenever "Maximum discount (%)" is set, as it may be large.
     *
     * @param int|list<int> $shops
     */
    public function unmeasured(int|array $shops, string $subject, string $reason): ?LimitBreach
    {
        $limit = $this->discountLimit($shops);

        return $limit > 0 ? new LimitBreach(LimitBreach::DISCOUNT, $subject, null, $limit, null, null, $reason) : null;
    }

    /**
     * @param int|list<int> $shops
     */
    public function discountLimit(int|array $shops): int
    {
        return $this->lowest(fn (int $idShop): int => $this->settings->maxDiscountPercent($idShop), $shops);
    }

    /**
     * @param int|list<int> $shops
     */
    public function priceChangeLimit(int|array $shops): int
    {
        return $this->lowest(fn (int $idShop): int => $this->settings->maxPriceChangePercent($idShop), $shops);
    }

    /**
     * A price going from $before to $after (tax excluded), measured against "Maximum price change (%)".
     *
     * @param int|list<int> $shops
     */
    public function priceChange(int|array $shops, string $subject, float $before, float $after): ?LimitBreach
    {
        $change = self::changePercent($before, $after);
        $limit = $this->priceChangeLimit($shops);
        if (null === $change || !self::exceeds($change, $limit)) {
            return null;
        }

        return new LimitBreach(LimitBreach::PRICE_CHANGE, $subject, $change, $limit, $before, $after);
    }

    /**
     * The lowest limit set among the shops; 0 (no limit) only when none of them has one.
     *
     * @param \Closure(int): int $read
     * @param int|list<int> $shops
     */
    private function lowest(\Closure $read, int|array $shops): int
    {
        $ids = self::ALL_SHOPS === $shops ? ($this->allShopIds)() : (is_int($shops) ? [$shops] : $shops);
        if ([] === $ids) {
            // No shop listed: the value of every shop (global), never "no limit" by default.
            $ids = [self::ALL_SHOPS];
        }
        $limits = array_filter(array_map($read, array_values(array_unique($ids))), static fn (int $limit): bool => $limit > 0);

        return [] === $limits ? 0 : min($limits);
    }

    /**
     * Before a write: refuses it when a breach is not confirmed, records the override when it is.
     *
     * @param list<LimitBreach> $breaches
     *
     * @throws ConflictException when a limit is exceeded without confirm_over_limit
     * @throws ToolException when the override cannot be recorded in the audit log (nothing is saved then)
     */
    public function enforce(array $breaches, GuardedCall $call): void
    {
        if ([] === $breaches) {
            return;
        }
        if (!$call->confirmed) {
            throw self::refusal($breaches);
        }
        $this->recordOverride($breaches, $call);
    }

    /**
     * Records in the audit log that the user confirmed writes above the limits. Called before the
     * write: an override that cannot be traced is not made.
     *
     * @param list<LimitBreach> $breaches
     */
    public function recordOverride(array $breaches, GuardedCall $call): void
    {
        if ([] === $breaches) {
            return;
        }
        $message = sprintf('%s: confirm_over_limit on %d write(s) above the limits. %s', $call->tool, count($breaches), $breaches[0]->describe());
        $details = self::auditDetails($call->tool, $breaches);
        $context = $call->context;

        try {
            $id = $this->auditLog->add(new AuditEntry(
                $context->token->id,
                (int) $context->employee->id,
                $context->idShop,
                self::AUDIT_EVENT,
                AuditEntry::STATUS_OK,
                $message,
                $details,
                0,
                $context->clientIp
            ));
        } catch (\Throwable $e) {
            $this->logger->error('Price limit override could not be audited: ' . $e->getMessage(), ['tool' => $call->tool, 'id_shop' => $context->idShop]);
            $id = null;
        }
        if (null === $id) {
            throw new ToolException(
                'The write is above the limits of the shop and its confirmation could not be recorded in the audit log: nothing was saved.',
                'Retry in a moment; the error is in Advanced Parameters > Logs.'
            );
        }
        $this->logger->warning($message, ['id_shop' => $context->idShop, 'id_mintymcpserver_log' => $id], (int) $context->employee->id);
    }

    /**
     * The breaches as JSON for the arguments column, as many as fit in it (the column keeps its
     * first characters only, which would break the JSON), then the count of those left out.
     *
     * @param list<LimitBreach> $breaches
     */
    public static function auditDetails(string $tool, array $breaches): ?string
    {
        $listed = array_map(static fn (LimitBreach $breach): array => $breach->toArray(), array_slice($breaches, 0, self::AUDITED));
        do {
            $json = json_encode([
                'tool' => $tool,
                'count' => count($breaches),
                'breaches' => $listed,
                'not_listed' => count($breaches) - count($listed),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (false === $json) {
                return null;
            }
            if (mb_strlen($json) <= AuditLogRepository::MAX_ARGUMENTS_LENGTH || [] === $listed) {
                return $json;
            }
            array_pop($listed);
        } while (true);
    }

    /**
     * What a dry run (or a confirmed write) tells about the limits: nothing when every value is within them.
     *
     * @param list<LimitBreach> $breaches
     *
     * @return array{over_limit?: list<array<string, mixed>>, limit_warning?: string}
     */
    public static function report(array $breaches, bool $confirmed): array
    {
        if ([] === $breaches) {
            return [];
        }

        return [
            'over_limit' => array_map(static fn (LimitBreach $breach): array => $breach->toArray(), $breaches),
            'limit_warning' => $confirmed
                ? 'Above the business limits of this shop, confirmed with confirm_over_limit: the write goes through and is recorded in the audit log.'
                : 'Above the business limits of this shop: without confirm_over_limit true the write is refused. Tell the user the value and '
                    . 'the limit, and call again with confirm_over_limit true only if they confirm. ' . self::CONFIRM_FIRST_SIMULATE,
        ];
    }

    /**
     * @param list<LimitBreach> $breaches
     */
    public static function refusal(array $breaches): ConflictException
    {
        $described = array_map(static fn (LimitBreach $breach): string => $breach->describe(), array_slice($breaches, 0, self::SHOWN));
        $more = count($breaches) - count($described);

        return new ConflictException(
            implode(' ', $described) . ($more > 0 ? sprintf(' And %d more.', $more) : '') . ' Nothing was saved.',
            'Tell the user the value and the limit. Call again with confirm_over_limit true only if they confirm (the override is '
            . 'recorded in the audit log); the limits are set in ' . self::SETTINGS_PATH . '. ' . self::CONFIRM_FIRST_SIMULATE,
            [self::CONFIRM_ARGUMENT => 'required above the limit']
        );
    }

    /**
     * Discount in percent of $regular that brings the price to $final. null when there is no price
     * to compare with; 0 when the "discount" raises the price.
     */
    public static function percentOff(float $regular, float $final): ?float
    {
        if ($regular <= 0) {
            return null;
        }

        return max(0.0, ($regular - $final) / $regular * 100);
    }

    /**
     * Change in percent of $before, up or down. null when the former price is 0 (no ratio).
     */
    public static function changePercent(float $before, float $after): ?float
    {
        if ($before <= 0) {
            return null;
        }

        return abs($after - $before) / $before * 100;
    }

    /**
     * Strictly above the limit; a limit of 0 means no limit. A value at the limit is allowed.
     */
    public static function exceeds(float $value, int $limit): bool
    {
        return $limit > 0 && $value > $limit + self::EPSILON;
    }
}
