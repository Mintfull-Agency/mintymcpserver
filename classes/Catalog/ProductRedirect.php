<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog;

use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;

/**
 * What a visitor gets on the page of a product that is disabled or not in the shop: the
 * redirect_type and id_type_redirected of the product, as PrestaShop's RedirectType and
 * RedirectOption define them (the same ten values from PrestaShop 8.1.0 to 9.2).
 *
 * The front controller only reads them when the product is disabled (or not in the shop): an
 * enabled product, even with visibility "none", still answers 200. "default" follows the shop
 * setting PS_PRODUCT_REDIRECTION_DEFAULT (Shop Parameters > Product settings).
 */
final class ProductRedirect
{
    public const DEFAULT = 'default';
    public const NOT_FOUND = '404';
    public const GONE = '410';
    public const SUCCESS_DISPLAYED = '200-displayed';
    public const NOT_FOUND_DISPLAYED = '404-displayed';
    public const GONE_DISPLAYED = '410-displayed';
    public const CATEGORY_PERMANENT = '301-category';
    public const CATEGORY_TEMPORARY = '302-category';
    public const PRODUCT_PERMANENT = '301-product';
    public const PRODUCT_TEMPORARY = '302-product';

    public const TYPES = [
        self::DEFAULT,
        self::NOT_FOUND,
        self::GONE,
        self::SUCCESS_DISPLAYED,
        self::NOT_FOUND_DISPLAYED,
        self::GONE_DISPLAYED,
        self::CATEGORY_PERMANENT,
        self::CATEGORY_TEMPORARY,
        self::PRODUCT_PERMANENT,
        self::PRODUCT_TEMPORARY,
    ];

    /** Types that send the visitor away: a target is read. */
    public const PRODUCT_TYPES = [self::PRODUCT_PERMANENT, self::PRODUCT_TEMPORARY];
    public const CATEGORY_TYPES = [self::CATEGORY_PERMANENT, self::CATEGORY_TEMPORARY];

    /** Types that answer the visitor with an error status: the URL drops out of search engines without passing its value on. */
    public const ERROR_TYPES = [self::NOT_FOUND, self::GONE, self::NOT_FOUND_DISPLAYED, self::GONE_DISPLAYED];

    /** Value of the shop setting when it is missing, as the core's GeneralConfiguration reads it. */
    public const SHOP_FALLBACK = self::NOT_FOUND;

    /**
     * @param int $targetId product or category id, 0 for none (a category type then sends to the main category of the product)
     */
    private function __construct(public readonly string $type, public readonly int $targetId)
    {
    }

    /**
     * From the tool arguments. The target belongs to the type: a product type needs one, a
     * category type takes the main category of the product when it has none, the other types none.
     *
     * @throws InvalidArgumentsException
     */
    public static function fromArguments(string $type, ?int $targetId): self
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentsException(
                sprintf('Argument "redirect_type" must be one of: %s.', implode(', ', self::TYPES)),
                null,
                ['redirect_type' => 'unknown value']
            );
        }
        if (null !== $targetId && $targetId < 0) {
            throw new InvalidArgumentsException('Argument "redirect_target_id" must be a positive id.', null, ['redirect_target_id' => 'negative']);
        }
        $targetId ??= 0;

        if (in_array($type, self::PRODUCT_TYPES, true) && 0 === $targetId) {
            throw new InvalidArgumentsException(
                sprintf('redirect_type "%s" needs redirect_target_id: the product the visitors are sent to.', $type),
                'Find the product with products_search, or use 301-category to send them to the main category. Nothing was changed.',
                ['redirect_target_id' => 'required']
            );
        }
        if (!self::hasTarget($type) && 0 !== $targetId) {
            throw new InvalidArgumentsException(
                sprintf('redirect_type "%s" sends nobody anywhere: redirect_target_id is only read with 301/302-product and 301/302-category.', $type),
                'Leave redirect_target_id out, or pick a redirect type. Nothing was changed.',
                ['redirect_target_id' => 'not used by this type']
            );
        }

        return new self($type, $targetId);
    }

    public function isProduct(): bool
    {
        return in_array($this->type, self::PRODUCT_TYPES, true);
    }

    public function isCategory(): bool
    {
        return in_array($this->type, self::CATEGORY_TYPES, true);
    }

    public static function hasTarget(string $type): bool
    {
        return in_array($type, self::PRODUCT_TYPES, true) || in_array($type, self::CATEGORY_TYPES, true);
    }

    /**
     * Checks the target once it was read from the shop.
     *
     * @param int $idProduct the product redirected, 0 while it is being created
     * @param array{active: bool, root?: bool}|null $target the target on this shop, null when it is not on it
     *
     * @throws InvalidArgumentsException
     */
    public function assertTarget(int $idProduct, ?array $target): void
    {
        if (0 === $this->targetId) {
            return;
        }
        if ($this->isProduct() && $this->targetId === $idProduct) {
            throw new InvalidArgumentsException(
                sprintf('Product #%d cannot redirect to itself.', $idProduct),
                'Pick another product, or 301-category for its main category. Nothing was changed.',
                ['redirect_target_id' => 'the product itself']
            );
        }
        $kind = $this->isProduct() ? 'Product' : 'Category';
        if (null === $target) {
            throw new InvalidArgumentsException(
                sprintf('%s #%d does not exist in this shop: it cannot be the redirect target.', $kind, $this->targetId),
                ($this->isProduct() ? 'Find the product with products_search.' : 'Find the category with categories_list.') . ' Nothing was changed.',
                ['redirect_target_id' => 'not in this shop']
            );
        }
        if (true === ($target['root'] ?? false)) {
            throw new InvalidArgumentsException(
                sprintf('Category #%d is a root category: visitors cannot be sent to it.', $this->targetId),
                'Pick a category under the home category (see categories_list). Nothing was changed.',
                ['redirect_target_id' => 'root category']
            );
        }
        if (!$target['active']) {
            throw new InvalidArgumentsException(
                sprintf('%s #%d is disabled: the visitors sent there would land on an error page.', $kind, $this->targetId),
                'Pick an enabled ' . strtolower($kind) . ', or enable that one first. Nothing was changed.',
                ['redirect_target_id' => 'disabled']
            );
        }
    }

    /**
     * 301/302-category without a target: the front office sends visitors to the product's main category.
     */
    public function goesToMainCategory(): bool
    {
        return $this->isCategory() && 0 === $this->targetId;
    }

    /**
     * Checks the main category a 301/302-category without target sends visitors to: when the front
     * office cannot reach it (not on the shop, a root, disabled), they get a 404 instead.
     *
     * @param array{active: bool, root?: bool}|null $category the main category on this shop, null when it is not on it
     *
     * @throws InvalidArgumentsException
     */
    public function assertMainCategory(int $idCategory, ?array $category): void
    {
        if (!$this->goesToMainCategory()) {
            return;
        }
        $reason = self::unreachableReason($category);
        if (null === $reason) {
            return;
        }
        throw new InvalidArgumentsException(
            sprintf(
                'The main category of the product (#%d) %s: with %s and no redirect_target_id, its visitors would get a 404, not a redirect.',
                $idCategory,
                $reason,
                $this->type
            ),
            'Pass redirect_target_id with an enabled category, or give the product another main category (id_category_default) first. Nothing was changed.',
            ['redirect_target_id' => 'main category unreachable']
        );
    }

    /**
     * Why the front office cannot send visitors to a category, null when it can.
     *
     * @param array{active: bool, root?: bool}|null $category the category on this shop, null when it is not on it
     */
    public static function unreachableReason(?array $category): ?string
    {
        return match (true) {
            null === $category => 'is not on this shop',
            true === ($category['root'] ?? false) => 'is a root category',
            !$category['active'] => 'is disabled',
            default => null,
        };
    }

    /**
     * For a product whose main category changes in a call without redirect_type: the note to give
     * when its redirect, as it stands (its own, or the shop's for "default"), goes to the main
     * category and the new one cannot be reached. The write itself is not refused: the redirect
     * only matters once the product is disabled.
     *
     * @param array{active: bool, root?: bool}|null $category the new main category on this shop
     */
    public static function mainCategoryNote(string $effectiveType, int $targetId, int $idCategory, ?array $category): ?string
    {
        if (!in_array($effectiveType, self::CATEGORY_TYPES, true) || 0 !== $targetId) {
            return null;
        }
        $reason = self::unreachableReason($category);

        return null === $reason ? null : sprintf(
            'Its redirect %s goes to its main category, and the new one (#%d) %s: while the product is disabled, visitors would get '
            . 'a 404, not a redirect. Offer the user another id_category_default, or redirect_type with a redirect_target_id.',
            $effectiveType,
            $idCategory,
            $reason
        );
    }

    /**
     * The type the front office applies: "default" (or empty) follows the shop setting.
     */
    public static function effective(string $type, string $shopDefault): string
    {
        if ('' !== $type && self::DEFAULT !== $type) {
            return $type;
        }

        return in_array($shopDefault, self::TYPES, true) && self::DEFAULT !== $shopDefault ? $shopDefault : self::SHOP_FALLBACK;
    }

    /**
     * What a visitor of the product page gets while the product is disabled, in words.
     *
     * @param int $targetId 0 for a category type means the main category of the product
     */
    public static function describe(string $type, int $targetId, string $shopDefault): string
    {
        $effective = self::effective($type, $shopDefault);
        $from = self::DEFAULT === $type || '' === $type ? sprintf('the shop default (%s): ', $effective) : '';

        return $from . match ($effective) {
            self::PRODUCT_PERMANENT => sprintf('permanent redirect (301) to product #%d', $targetId),
            self::PRODUCT_TEMPORARY => sprintf('temporary redirect (302) to product #%d', $targetId),
            self::CATEGORY_PERMANENT => 0 === $targetId ? 'permanent redirect (301) to the main category of the product' : sprintf('permanent redirect (301) to category #%d', $targetId),
            self::CATEGORY_TEMPORARY => 0 === $targetId ? 'temporary redirect (302) to the main category of the product' : sprintf('temporary redirect (302) to category #%d', $targetId),
            self::SUCCESS_DISPLAYED => 'the product page stays, marked as no longer available (HTTP 200)',
            self::NOT_FOUND_DISPLAYED => 'the product page stays, marked as no longer available, with an HTTP 404 status',
            self::GONE_DISPLAYED => 'the product page stays, marked as no longer available, with an HTTP 410 status',
            self::GONE => 'a "gone" error page (HTTP 410)',
            default => 'a "page not found" error page (HTTP 404)',
        };
    }
}
