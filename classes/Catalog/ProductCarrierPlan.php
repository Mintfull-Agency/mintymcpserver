<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;

/**
 * What a bulk change of the carriers ticked on products does, product by product, and what the
 * merchant must know before it is written. Pure, so that every rule is unit tested.
 *
 * The rules of PrestaShop that drive the notes (Carrier::getAvailableCarrierList(), the same from
 * 1.7.8 to 9.2):
 * - a product with no carrier ticked accepts every carrier of the shop (product_carrier, per shop);
 * - a disabled carrier is offered nowhere, and the core leaves it out of the product's list: a
 *   product with only disabled carriers ticked accepts every carrier too;
 * - only the carriers of the shop are offered: a product whose enabled carriers are all of other
 *   shops is offered none there, and cannot be ordered.
 *
 * Carriers are handled by reference (id_reference): an edited carrier keeps its reference.
 */
final class ProductCarrierPlan
{
    public const ADD = 'add_carriers';
    public const REMOVE = 'remove_carriers';
    public const SET = 'set_carriers';
    public const CLEAR = 'clear_carriers';
    public const ACTIONS = [self::ADD, self::REMOVE, self::SET, self::CLEAR];

    public const MAX_DESIGNATIONS = 50;
    /** Ids listed in a note before the rest is only counted. */
    private const NOTE_IDS = 50;

    /**
     * @param array<int, list<int>> $after references ticked after the change, for each product it changes
     * @param list<string> $notes
     */
    private function __construct(public readonly array $after, public readonly array $notes)
    {
    }

    /**
     * The carriers argument: ids (integers, or digits) and names.
     *
     * @return list<int|string>
     *
     * @throws InvalidArgumentsException
     */
    public static function designations(mixed $raw): array
    {
        if (null === $raw) {
            return [];
        }
        $items = is_array($raw) ? array_values($raw) : [$raw];
        if (count($items) > self::MAX_DESIGNATIONS) {
            throw self::invalid(sprintf('carriers takes %d carriers at most.', self::MAX_DESIGNATIONS));
        }
        $designations = [];
        foreach ($items as $item) {
            if (is_int($item) || (is_string($item) && 1 === preg_match('/^\s*\d+\s*$/', $item))) {
                if ((int) $item <= 0) {
                    throw self::invalid('carriers takes positive ids.');
                }
                $designations[] = (int) $item;
            } elseif (is_string($item) && '' !== trim($item)) {
                $designations[] = trim($item);
            } else {
                throw self::invalid('carriers takes a list of carrier ids or names, e.g. [12, "Colissimo"].');
            }
        }

        return array_values(array_unique($designations, SORT_REGULAR));
    }

    /**
     * The carriers of the shop the agent designated, one per reference, in the order given.
     *
     * @param list<array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}> $shopCarriers current carriers of the shop
     * @param list<int|string> $designations
     * @param array<int, int> $referenceOfId reference of each designated id, deleted versions included
     *
     * @return list<array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}>
     *
     * @throws NotFoundException when a carrier is not on the shop
     * @throws InvalidArgumentsException when a name is given to several carriers
     */
    public static function resolve(array $shopCarriers, array $designations, array $referenceOfId): array
    {
        $byReference = [];
        $byName = [];
        foreach ($shopCarriers as $carrier) {
            $byReference[$carrier['id_reference']] ??= $carrier;
            $byName[mb_strtolower(trim($carrier['name']))][] = $carrier;
        }
        $resolved = [];
        $unknown = [];
        foreach ($designations as $designation) {
            if (is_int($designation)) {
                $carrier = $byReference[$referenceOfId[$designation] ?? 0] ?? null;
            } else {
                $named = $byName[mb_strtolower($designation)] ?? [];
                if (count($named) > 1) {
                    throw new InvalidArgumentsException(
                        sprintf('Several carriers of this shop are named "%s" (ids %s).', $designation, implode(', ', array_column($named, 'id'))),
                        'Give the id of the one you mean instead of its name (see carriers_list). Nothing was changed.',
                        ['carriers' => 'ambiguous name']
                    );
                }
                $carrier = $named[0] ?? null;
            }
            if (null === $carrier) {
                $unknown[] = is_int($designation) ? (string) $designation : '"' . $designation . '"';
                continue;
            }
            $resolved[$carrier['id_reference']] ??= $carrier;
        }
        if ([] !== $unknown) {
            $offered = array_map(static fn (array $c): string => sprintf('%s (id %d)', $c['name'], $c['id']), $shopCarriers);
            throw new NotFoundException(
                sprintf('No carrier %s on this shop.', implode(', ', $unknown)),
                'Carriers of this shop: ' . ([] === $offered ? 'none' : implode(', ', $offered)) . '. Ids and names come from carriers_list. Nothing was changed.'
            );
        }

        return array_values($resolved);
    }

    /**
     * @param list<int> $matched products of the selection, in id order
     * @param array<int, list<int>> $current references ticked by product ([] or absent: none, every carrier accepted)
     * @param list<array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}> $target carriers of the action ([] for clear_carriers)
     * @param array<int, array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}> $known current carriers by reference,
     *                                                                                          those ticked now and those of the action
     */
    public static function plan(string $action, array $matched, array $current, array $target, array $known): self
    {
        $references = array_column($target, 'id_reference');
        sort($references);
        // What the core keeps of a list: its enabled carriers. None kept, the product accepts every carrier.
        $enabled = static fn (array $list): array => array_values(array_filter($list, static fn (int $reference): bool => $known[$reference]['active'] ?? false));
        $after = [];
        $opened = [];
        $restricted = [];
        $kept = [];
        $stranded = [];
        foreach ($matched as $idProduct) {
            $now = $current[$idProduct] ?? [];
            sort($now);
            $new = match ($action) {
                self::ADD => array_values(array_unique(array_merge($now, $references))),
                self::REMOVE => array_values(array_diff($now, $references)),
                self::SET => $references,
                default => [],
            };
            sort($new);
            if ($new === $now) {
                continue;
            }
            $openNow = [] === $enabled($now);
            $openAfter = [] === $enabled($new);
            if (self::REMOVE === $action && $openAfter && !$openNow) {
                $kept[] = $idProduct;
                continue;
            }
            if ($openNow && !$openAfter) {
                $restricted[] = $idProduct;
            } elseif (!$openNow && $openAfter) {
                $opened[] = $idProduct;
            }
            if (!$openAfter && [] === array_filter($enabled($new), static fn (int $reference): bool => $known[$reference]['on_shop'] ?? false)) {
                $stranded[] = $idProduct;
            }
            $after[$idProduct] = $new;
        }

        $notes = [];
        $disabled = array_column(array_filter($target, static fn (array $c): bool => !$c['active']), 'name');
        if ([] !== $disabled && self::REMOVE !== $action) {
            $notes[] = sprintf(
                '%s %s disabled in Shipping > Carriers: a disabled carrier is offered nowhere, even on the products where it is ticked, and PrestaShop '
                . 'leaves it out of their list (a product with only disabled carriers ticked accepts every carrier of the shop). Enable it there for it to be offered.',
                implode(', ', $disabled),
                1 === count($disabled) ? 'is' : 'are'
            );
        }
        if ([] !== $restricted) {
            $notes[] = sprintf(
                '%d products had no enabled carrier ticked (none, or only disabled ones), so every carrier of the shop was offered for them: after this, '
                . 'only their ticked carriers are offered (%s).',
                count($restricted),
                self::ids($restricted)
            );
        }
        if ([] !== $kept) {
            $notes[] = sprintf(
                '%d products keep their carriers: removing %s would leave no enabled carrier ticked, and PrestaShop then offers every carrier of the shop, '
                . 'the removed ones included. Give them other carriers with set_carriers, or use clear_carriers if every carrier is wanted (%s).',
                count($kept),
                implode(', ', array_column($target, 'name')),
                self::ids($kept)
            );
        }
        if ([] !== $opened) {
            $notes[] = sprintf(
                'After this, %d products have no enabled carrier ticked (none, or only disabled ones): every carrier of the shop is offered for them (%s).',
                count($opened),
                self::ids($opened)
            );
        }
        if ([] !== $stranded) {
            $notes[] = sprintf(
                'After this, %d products have only carriers of other shops among their enabled ones: PrestaShop offers them no carrier on this shop, so they '
                . 'cannot be ordered here. Add a carrier of this shop, or the shop to the carrier in Shipping > Carriers (%s).',
                count($stranded),
                self::ids($stranded)
            );
        }

        return new self($after, $notes);
    }

    /**
     * Whether a product with these carriers ticked accepts every carrier of the shop: none of them is
     * enabled (none ticked, or only disabled ones), and the core then ignores the list.
     *
     * @param list<array{active: bool}> $ticked
     */
    public static function acceptsEveryCarrier(array $ticked): bool
    {
        foreach ($ticked as $carrier) {
            if ($carrier['active']) {
                return false;
            }
        }

        return true;
    }

    /**
     * The carriers ticked before the change, grouped by list, to set each group back with set_carriers
     * (or clear_carriers for an empty list). Carriers are given by their current id.
     *
     * @param array<int, list<int>> $current references ticked by product
     * @param list<int> $productIds the products changed
     * @param array<int, array{id: int, id_reference: int, name: string, active: bool, on_shop: bool}> $known current carriers by reference
     *
     * @return list<array{carrier_ids: list<int>, product_ids: list<int>}>
     */
    public static function previous(array $current, array $productIds, array $known): array
    {
        $groups = [];
        foreach ($productIds as $idProduct) {
            $ids = [];
            foreach ($current[$idProduct] ?? [] as $reference) {
                if (isset($known[$reference])) {
                    $ids[] = $known[$reference]['id'];
                }
            }
            sort($ids);
            $key = implode(',', $ids);
            $groups[$key] ??= ['carrier_ids' => $ids, 'product_ids' => []];
            $groups[$key]['product_ids'][] = $idProduct;
        }

        return array_values($groups);
    }

    /**
     * @param list<int> $ids
     */
    private static function ids(array $ids): string
    {
        $more = count($ids) - self::NOTE_IDS;

        return 'ids ' . implode(',', array_slice($ids, 0, self::NOTE_IDS)) . ($more > 0 ? sprintf(' and %d more', $more) : '');
    }

    private static function invalid(string $message): InvalidArgumentsException
    {
        return new InvalidArgumentsException($message, 'Give carrier ids or names from carriers_list. Nothing was changed.', ['carriers' => $message]);
    }
}
