<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

use Mintfull\MintyMcpServer\Exception\ConflictException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Security\AuthContext;
use Mintfull\MintyMcpServer\Security\ShopAuthority;

/**
 * Multistore rules of the catalog structure: an object is read on the shop of the token only,
 * created on that shop (or on every shop on request), and a write on an object other shops
 * also have is refused unless all_shops is true and the employee manages each of them.
 */
class ShopScope
{
    public function __construct(private readonly ShopLinks $links)
    {
    }

    /**
     * @throws NotFoundException when the object is not on the shop of the token
     */
    public function assertOnShop(string $table, int $id, AuthContext $ctx, string $label, string $hint): void
    {
        if (!$this->links->isOnShop($table, $id, $ctx->idShop)) {
            throw new NotFoundException(sprintf('No %s #%d on this shop.', $label, $id), $hint);
        }
    }

    /**
     * Refuses a write on an object other shops have, unless all_shops, and in any case
     * when the employee cannot manage one of its shops.
     *
     * @param list<int> $usedOn shops whose products or vouchers the write also changes (a deletion that
     *                          takes combinations or product values with it, or strips voucher restrictions),
     *                          even when the object is not on them
     * @param string $usedBy what $usedOn shops hold, for the message ("products", "vouchers"...)
     *
     * @return list<int> the other shops of the object, then the other shops of $usedOn
     */
    public function guardShared(
        string $table,
        int $id,
        AuthContext $ctx,
        bool $allShops,
        string $label,
        string $what,
        array $usedOn = [],
        string $usedBy = 'products',
    ): array {
        $own = array_values(array_diff($this->links->shopsOf($table, $id), [$ctx->idShop]));
        $byProducts = array_values(array_diff(array_unique(array_map('intval', $usedOn)), [$ctx->idShop], $own));
        $others = array_merge($own, $byProducts);
        ShopAuthority::assertManagesAll(array_merge([$ctx->idShop], $others), $ctx->employee, $label);
        if ([] !== $others && !$allShops) {
            $where = [];
            if ([] !== $own) {
                $where[] = 'is also on ' . $this->names($own);
            }
            if ([] !== $byProducts) {
                $where[] = 'is used by ' . $usedBy . ' of ' . $this->names($byProducts);
            }
            throw new ConflictException(
                sprintf(
                    'The %s #%d %s: %s changes it there too. Tell the user, then call again with all_shops true if they agree.',
                    $label,
                    $id,
                    implode(' and ', $where),
                    $what
                ),
                'Name the shops to the user and wait for their go before calling again with all_shops true.'
            );
        }

        return $others;
    }

    /**
     * Shops a new object goes to: this one, or every shop when all_shops is true.
     *
     * @return list<int>
     */
    public function creationShops(AuthContext $ctx, bool $allShops, string $label): array
    {
        $shops = $allShops ? $this->links->allShopIds() : [$ctx->idShop];
        if ([] === $shops) {
            $shops = [$ctx->idShop];
        }
        ShopAuthority::assertManagesAll($shops, $ctx->employee, $label);

        return $shops;
    }

    /**
     * @param list<int> $shopIds
     *
     * @return list<array{id_shop: int, name: string}>
     */
    public function describe(array $shopIds): array
    {
        $names = $this->links->shopNames();

        return array_map(static fn (int $id): array => ['id_shop' => $id, 'name' => $names[$id] ?? ''], $shopIds);
    }

    /**
     * Shops of the cart rules a deletion rewrites, to pass as usedOn to guardShared().
     *
     * @param list<array{id_cart_rule: int, name: string, shops: list<int>}> $cartRules
     *
     * @return list<int>
     */
    public static function cartRuleShops(array $cartRules): array
    {
        $shops = [];
        foreach ($cartRules as $cartRule) {
            array_push($shops, ...$cartRule['shops']);
        }

        return array_values(array_unique($shops));
    }

    /**
     * Cart rules a deletion rewrites, for a dry run report: id, name and shops.
     *
     * @param list<array{id_cart_rule: int, name: string, shops: list<int>}> $cartRules
     *
     * @return list<array{id_cart_rule: int, name: string, shops: list<array{id_shop: int, name: string}>}>
     */
    public function describeCartRules(array $cartRules): array
    {
        return array_map(fn (array $cartRule): array => [
            'id_cart_rule' => $cartRule['id_cart_rule'],
            'name' => $cartRule['name'],
            'shops' => $this->describe($cartRule['shops']),
        ], $cartRules);
    }

    public function links(): ShopLinks
    {
        return $this->links;
    }

    /**
     * @param list<int> $shopIds
     */
    private function names(array $shopIds): string
    {
        $names = $this->links->shopNames();

        return implode(', ', array_map(static fn (int $id): string => ($names[$id] ?? '#' . $id) . ' (' . $id . ')', $shopIds));
    }
}
