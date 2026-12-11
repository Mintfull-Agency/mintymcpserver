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
 * call; 0 switches a limit off.
 *
 * A write above a limit is refused unless the call passes confirm_over_limit true, once the user
 * has confirmed; such a write is then recorded in the audit log (event pricing.over_limit) before
 * anything is saved. A discount or a price change that cannot be measured (an amount without a
 * price to compare it with, a former price of 0) is never refused.
 */
final class PriceGuard
{
    public const CONFIRM_ARGUMENT = 'confirm_over_limit';
    /** The "tool" column of the audit log row written when a limit is overridden. */
    public const AUDIT_EVENT = 'pricing.over_limit';
    public const SETTINGS_PATH = 'Advanced Parameters > MCP server > Settings';
    public const SCHEMA_DESCRIPTION = 'true: write even above the business limits of the shop ("Maximum discount (%)" and "Maximum price '
        . 'change (%)" in the module Settings), only after the user has confirmed the value; the override is recorded in the audit log. '
        . 'Default false: such a write is refused with the value and the limit.';

    /** Breaches named in an error message or an audit row before the rest is only counted. */
    private const SHOWN = 5;
    private const AUDITED = 20;
    private const EPSILON = 0.000001;

    public function __construct(
        private readonly ModuleSettings $settings,
        private readonly AuditLogRepository $auditLog,
        private readonly ModuleLogger $logger,
    ) {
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
     * A discount of $percent % of the price, measured against "Maximum discount (%)" of the shop.
     * null: the discount cannot be compared with a price, it is never refused.
     */
    public function discount(int $idShop, string $subject, ?float $percent): ?LimitBreach
    {
        $limit = $this->settings->maxDiscountPercent($idShop);
        if (null === $percent || !self::exceeds($percent, $limit)) {
            return null;
        }

        return new LimitBreach(LimitBreach::DISCOUNT, $subject, $percent, $limit);
    }

    /**
     * A price going from $before to $after (tax excluded), measured against "Maximum price change (%)".
     */
    public function priceChange(int $idShop, string $subject, float $before, float $after): ?LimitBreach
    {
        $change = self::changePercent($before, $after);
        $limit = $this->settings->maxPriceChangePercent($idShop);
        if (null === $change || !self::exceeds($change, $limit)) {
            return null;
        }

        return new LimitBreach(LimitBreach::PRICE_CHANGE, $subject, $change, $limit, $before, $after);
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
        $details = json_encode([
            'tool' => $call->tool,
            'count' => count($breaches),
            'breaches' => array_map(static fn (LimitBreach $breach): array => $breach->toArray(), array_slice($breaches, 0, self::AUDITED)),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $context = $call->context;

        try {
            $id = $this->auditLog->add(new AuditEntry(
                $context->token->id,
                (int) $context->employee->id,
                $context->idShop,
                self::AUDIT_EVENT,
                AuditEntry::STATUS_OK,
                $message,
                false === $details ? null : $details,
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
                    . 'the limit, and call again with confirm_over_limit true only if they confirm.',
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
            . 'recorded in the audit log); the limits are set in ' . self::SETTINGS_PATH . '.',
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
