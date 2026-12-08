<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Seo;

use Mintfull\MintyMcpServer\Catalog\ProductRedirect;

/**
 * Audits of the search engine fields stored in the shop (products, categories, CMS pages,
 * brands) and of product completeness for answer engines. Read only: corrections go through
 * the catalogue and CMS tools.
 *
 * Every audit answers a page of entries (one per item and language with at least one issue)
 * plus counts over everything audited, so the agent sees the size of the job at once.
 */
class SeoAuditService
{
    public const PRODUCT_CHECKS = [
        'meta_title_missing', 'meta_title_too_long', 'meta_title_duplicate',
        'meta_description_missing', 'meta_description_too_short', 'meta_description_too_long', 'meta_description_duplicate',
        'link_rewrite_duplicate', 'description_missing', 'description_too_short', 'disabled_without_redirect',
    ];
    public const CATEGORY_CHECKS = [
        'meta_title_missing', 'meta_title_too_long', 'meta_title_duplicate',
        'meta_description_missing', 'meta_description_too_short', 'meta_description_too_long', 'meta_description_duplicate',
        'link_rewrite_duplicate', 'description_missing', 'description_too_short', 'empty_category',
    ];
    public const CMS_CHECKS = [
        'meta_title_missing', 'meta_title_too_long', 'meta_title_duplicate',
        'meta_description_missing', 'meta_description_too_short', 'meta_description_too_long', 'meta_description_duplicate',
        'link_rewrite_duplicate', 'content_missing', 'content_too_short', 'not_indexable',
    ];
    public const BRAND_CHECKS = [
        'meta_title_missing', 'meta_title_too_long',
        'meta_description_missing', 'meta_description_too_short', 'meta_description_too_long',
        'description_missing', 'description_too_short', 'no_logo', 'inactive_with_products',
    ];

    private const BATCH = 500;

    /** @var \Closure(int): bool */
    private readonly \Closure $logoExists;

    /**
     * @param (\Closure(int): bool)|null $logoExists whether a brand has its logo file
     */
    public function __construct(private readonly SeoRepository $repository, ?\Closure $logoExists = null)
    {
        $this->logoExists = $logoExists ?? static fn (int $idManufacturer): bool => is_file(_PS_MANU_IMG_DIR_ . $idManufacturer . '.jpg');
    }

    /**
     * disabled_without_redirect is only judged on disabled products ($active false), once per product: on
     * the first language audited, since the redirect is the same in every language.
     *
     * @param array<int, string> $languages ISO code by language id
     * @param list<string> $checks
     * @param string $redirectDefault what the shop gives disabled products set to "default" (PS_PRODUCT_REDIRECTION_DEFAULT)
     *
     * @return array{entries: list<array<string, mixed>>, total: int, counts: array<string, int>}
     */
    public function auditProducts(int $idShop, array $languages, bool $active, array $checks, int $limit, int $offset, string $redirectDefault = ProductRedirect::SHOP_FALLBACK): array
    {
        $page = self::page($checks, $limit, $offset);
        $firstLanguage = true;
        foreach ($languages as $idLang => $iso) {
            $dupes = [];
            foreach (['meta_title', 'meta_description', 'link_rewrite'] as $column) {
                $dupes[$column] = $this->repository->productDuplicates($idShop, $idLang, $active, $column);
            }
            $afterId = 0;
            do {
                $rows = $this->repository->productSeoBatch($idShop, $idLang, $active, $afterId, self::BATCH);
                foreach ($rows as $row) {
                    $afterId = $row['id'];
                    $issues = array_merge(
                        TextChecks::metaTitle($row['meta_title'], isset($dupes['meta_title'][TextChecks::duplicateKey($row['meta_title'])])),
                        TextChecks::metaDescription($row['meta_description'], isset($dupes['meta_description'][TextChecks::duplicateKey($row['meta_description'])])),
                        self::linkRewrite($row['link_rewrite'], isset($dupes['link_rewrite'][TextChecks::duplicateKey($row['link_rewrite'])])),
                        TextChecks::bodyText($row['description'], TextChecks::CONTENT_MIN_WORDS),
                        $firstLanguage && !$active ? self::redirect($row['redirect_type'], $redirectDefault) : []
                    );
                    self::add($page, ['id_product' => $row['id'], 'name' => $row['name'], 'language' => $iso], $issues);
                }
            } while (count($rows) === self::BATCH);
            $firstLanguage = false;
        }

        return self::result($page);
    }

    /**
     * @param array<int, string> $languages ISO code by language id
     * @param list<string> $checks
     *
     * @return array{entries: list<array<string, mixed>>, total: int, counts: array<string, int>}
     */
    public function auditCategories(int $idShop, array $languages, bool $active, array $checks, int $limit, int $offset): array
    {
        $page = self::page($checks, $limit, $offset);
        foreach ($languages as $idLang => $iso) {
            $rows = $this->repository->categorySeoRows($idShop, $idLang, $active);
            $dupes = self::duplicates($rows, ['meta_title', 'meta_description', 'link_rewrite']);
            foreach ($rows as $row) {
                $issues = array_merge(
                    TextChecks::metaTitle($row['meta_title'], isset($dupes['meta_title'][TextChecks::duplicateKey($row['meta_title'])])),
                    TextChecks::metaDescription($row['meta_description'], isset($dupes['meta_description'][TextChecks::duplicateKey($row['meta_description'])])),
                    self::linkRewrite($row['link_rewrite'], isset($dupes['link_rewrite'][TextChecks::duplicateKey($row['link_rewrite'])])),
                    TextChecks::bodyText($row['description'], TextChecks::SHORT_TEXT_MIN_WORDS),
                    $row['active'] && 0 === $row['products'] ? [['check' => 'empty_category', 'value' => 0]] : []
                );
                self::add($page, ['id_category' => $row['id'], 'name' => $row['name'], 'language' => $iso, 'active' => $row['active']], $issues);
            }
        }

        return self::result($page);
    }

    /**
     * @param array<int, string> $languages ISO code by language id
     * @param list<string> $checks
     *
     * @return array{entries: list<array<string, mixed>>, total: int, counts: array<string, int>}
     */
    public function auditCmsPages(int $idShop, array $languages, array $checks, int $limit, int $offset): array
    {
        $page = self::page($checks, $limit, $offset);
        foreach ($languages as $idLang => $iso) {
            $rows = array_map(
                static fn (array $row): array => $row + ['seo_title' => '' !== trim($row['head_seo_title']) ? $row['head_seo_title'] : $row['title']],
                $this->repository->cmsSeoRows($idShop, $idLang)
            );
            $dupes = self::duplicates($rows, ['seo_title', 'meta_description', 'link_rewrite']);
            foreach ($rows as $row) {
                $issues = array_merge(
                    TextChecks::metaTitle($row['seo_title'], isset($dupes['seo_title'][TextChecks::duplicateKey($row['seo_title'])])),
                    TextChecks::metaDescription($row['meta_description'], isset($dupes['meta_description'][TextChecks::duplicateKey($row['meta_description'])])),
                    self::linkRewrite($row['link_rewrite'], isset($dupes['link_rewrite'][TextChecks::duplicateKey($row['link_rewrite'])])),
                    TextChecks::bodyText($row['content'], TextChecks::CONTENT_MIN_WORDS, 'content'),
                    $row['indexation'] ? [] : [['check' => 'not_indexable', 'value' => '']]
                );
                self::add($page, [
                    'page_id' => $row['id'],
                    'title' => $row['title'],
                    'seo_title' => $row['seo_title'],
                    'language' => $iso,
                    'active' => $row['active'],
                ], $issues);
            }
        }

        return self::result($page);
    }

    /**
     * @param array<int, string> $languages ISO code by language id
     * @param list<string> $checks
     *
     * @return array{entries: list<array<string, mixed>>, total: int, counts: array<string, int>}
     */
    public function auditBrands(int $idShop, array $languages, array $checks, int $limit, int $offset): array
    {
        $page = self::page($checks, $limit, $offset);
        $logos = [];
        foreach ($languages as $idLang => $iso) {
            foreach ($this->repository->brandRows($idShop, $idLang) as $row) {
                $logos[$row['id']] ??= ($this->logoExists)($row['id']);
                $issues = array_merge(
                    TextChecks::metaTitle($row['meta_title'], false),
                    TextChecks::metaDescription($row['meta_description'], false),
                    TextChecks::bodyText($row['description'], TextChecks::SHORT_TEXT_MIN_WORDS),
                    $logos[$row['id']] ? [] : [['check' => 'no_logo', 'value' => '']],
                    !$row['active'] && $row['products'] > 0 ? [['check' => 'inactive_with_products', 'value' => $row['products']]] : []
                );
                self::add($page, [
                    'brand_id' => $row['id'],
                    'name' => $row['name'],
                    'language' => $iso,
                    'active' => $row['active'],
                    'products_count' => $row['products'],
                ], $issues);
            }
        }

        return self::result($page);
    }

    /**
     * Products scored for answer engines, the least complete first.
     *
     * @return array{entries: list<array<string, mixed>>, total: int, average_score: ?int, audited: int}
     */
    public function auditCompleteness(int $idShop, int $idLang, bool $active, ?int $maxScore, int $limit, int $offset): array
    {
        $stockManaged = (bool) \Configuration::get('PS_STOCK_MANAGEMENT', null, null, $idShop);
        $orderDefault = (bool) \Configuration::get('PS_ORDER_OUT_OF_STOCK', null, null, $idShop);
        $scored = [];
        $sum = 0;
        $audited = 0;
        $afterId = 0;
        do {
            $rows = $this->repository->completenessBatch($idShop, $idLang, $active, $afterId, self::BATCH);
            foreach ($rows as $row) {
                $afterId = $row['id'];
                $result = ProductCompleteness::score($row + [
                    'stock_managed' => $stockManaged,
                    'orderable_out_of_stock' => 1 === $row['out_of_stock'] || (2 === $row['out_of_stock'] && $orderDefault),
                ]);
                ++$audited;
                $sum += $result['score'];
                if (null === $maxScore || $result['score'] <= $maxScore) {
                    $scored[] = ['id_product' => $row['id'], 'name' => $row['name'], 'score' => $result['score'], 'missing' => $result['missing']];
                }
            }
        } while (count($rows) === self::BATCH);
        usort($scored, static fn (array $a, array $b): int => [$a['score'], $a['id_product']] <=> [$b['score'], $b['id_product']]);

        return [
            'entries' => array_slice($scored, $offset, $limit),
            'total' => count($scored),
            'average_score' => 0 === $audited ? null : (int) round($sum / $audited),
            'audited' => $audited,
        ];
    }

    /**
     * A disabled product whose page answers 404 or 410: its URL drops out of search engines and its
     * links are lost, where a 301 to its category or a replacement would pass them on.
     *
     * @return list<array{check: string, value: string}>
     */
    private static function redirect(string $type, string $shopDefault): array
    {
        $effective = ProductRedirect::effective($type, $shopDefault);

        return in_array($effective, ProductRedirect::ERROR_TYPES, true)
            ? [['check' => 'disabled_without_redirect', 'value' => ProductRedirect::DEFAULT === $type ? $effective . ' (shop default)' : $effective]]
            : [];
    }

    /**
     * @return list<array{check: string, value: string|int}>
     */
    private static function linkRewrite(string $value, bool $duplicate): array
    {
        return $duplicate && '' !== trim($value) ? [['check' => 'link_rewrite_duplicate', 'value' => $value]] : [];
    }

    /**
     * Values shared by several rows, by column, normalized as TextChecks::duplicateKey().
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $columns
     *
     * @return array<string, array<string, true>>
     */
    private static function duplicates(array $rows, array $columns): array
    {
        $result = [];
        foreach ($columns as $column) {
            $seen = [];
            foreach ($rows as $row) {
                $key = TextChecks::duplicateKey((string) $row[$column]);
                if ('' !== $key) {
                    $seen[$key] = ($seen[$key] ?? 0) + 1;
                }
            }
            $result[$column] = array_map(static fn (): bool => true, array_filter($seen, static fn (int $count): bool => $count > 1));
        }

        return $result;
    }

    /**
     * @param list<string> $checks
     *
     * @return array{checks: list<string>, limit: int, offset: int, entries: list<array<string, mixed>>, total: int, counts: array<string, int>}
     */
    private static function page(array $checks, int $limit, int $offset): array
    {
        return ['checks' => $checks, 'limit' => $limit, 'offset' => $offset, 'entries' => [], 'total' => 0, 'counts' => array_fill_keys($checks, 0)];
    }

    /**
     * Counts the issues of one item (only the checks asked for) and keeps it when it falls in the page.
     *
     * @param array{checks: list<string>, limit: int, offset: int, entries: list<array<string, mixed>>, total: int, counts: array<string, int>} $page
     * @param array<string, mixed> $item
     * @param list<array{check: string, value: string|int}> $issues
     */
    private static function add(array &$page, array $item, array $issues): void
    {
        $issues = array_values(array_filter($issues, static fn (array $issue): bool => in_array($issue['check'], $page['checks'], true)));
        if ([] === $issues) {
            return;
        }
        foreach ($issues as $issue) {
            ++$page['counts'][$issue['check']];
        }
        if ($page['total'] >= $page['offset'] && count($page['entries']) < $page['limit']) {
            $page['entries'][] = $item + ['issues' => $issues];
        }
        ++$page['total'];
    }

    /**
     * @param array{checks: list<string>, limit: int, offset: int, entries: list<array<string, mixed>>, total: int, counts: array<string, int>} $page
     *
     * @return array{entries: list<array<string, mixed>>, total: int, counts: array<string, int>}
     */
    private static function result(array $page): array
    {
        return ['entries' => $page['entries'], 'total' => $page['total'], 'counts' => array_filter($page['counts'])];
    }
}
