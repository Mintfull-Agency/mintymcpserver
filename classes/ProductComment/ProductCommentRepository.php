<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ProductComment;

/**
 * Reviews of the productcomments module, read straight from its tables (the same from version 5 to 9):
 * product_comment, product_comment_grade, product_comment_criterion_lang, product_comment_report and
 * product_comment_usefulness. The module's own repository has no filter for these lists.
 *
 * Reviews belong to products: a shop sees the reviews of the products associated with it (product_shop).
 * Rows flagged deleted are left out, as the module's lists do.
 */
class ProductCommentRepository
{
    /** Length of the review text read for the list: enough for an excerpt, bounded in memory. */
    public const LIST_CONTENT_LENGTH = 500;
    /** Longest review text returned by product_comment_get: the module limits nothing, the column is a TEXT. */
    public const MAX_CONTENT_LENGTH = 10000;
    /** Reporters listed by product_comment_get; the count is always complete. */
    public const MAX_REPORTS = 50;

    public function __construct(private readonly \Db $db)
    {
    }

    /**
     * Reviews of the shop, newest first by id (ids grow with time: the primary key gives the order
     * without a sort on date_add, and the module's tables get no index of ours).
     *
     * The total comes from the counts per status, read once for the list: pending and validated
     * split every review, reported overlaps them.
     *
     * @return array{total: int, counts: array<string, int>, rows: list<array<string, mixed>>}
     */
    public function search(ReviewFilter $filter, int $idShop, int $idLang, int $limit, int $offset): array
    {
        $counts = $this->countByStatus($filter, $idShop);
        $total = null === $filter->status
            ? $counts[ReviewStatus::PENDING->value] + $counts[ReviewStatus::VALIDATED->value]
            : $counts[$filter->status->value];
        if (0 === $total || $offset >= $total) {
            return ['total' => $total, 'counts' => $counts, 'rows' => []];
        }

        $rows = $this->db->executeS(
            'SELECT ' . self::columns(self::LIST_CONTENT_LENGTH)
            . self::from($idShop)
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = pc.`id_product` AND pl.`id_lang` = ' . $idLang
            . ' AND pl.`id_shop` = ' . $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = pc.`id_customer`)'
            . self::conditions($filter, true)
            . ' ORDER BY pc.`id_product_comment` DESC'
            . ' LIMIT ' . $offset . ', ' . $limit
        );

        return ['total' => $total, 'counts' => $counts, 'rows' => is_array($rows) ? array_values($rows) : []];
    }

    /**
     * Number of reviews per status for the same filters, the status filter left out. Pending and
     * validated split the reviews (validate = 0 or not); a reported review is also one of them.
     *
     * @return array<string, int>
     */
    public function countByStatus(ReviewFilter $filter, int $idShop): array
    {
        $row = $this->db->getRow(
            'SELECT SUM(pc.`validate` = 0) AS pending, SUM(pc.`validate` <> 0) AS validated,'
            . ' SUM(EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'product_comment_report` r WHERE r.`id_product_comment` = pc.`id_product_comment`)) AS reported'
            . self::from($idShop)
            . self::conditions($filter, false),
            false
        );
        $counts = array_fill_keys(ReviewStatus::values(), 0);
        foreach (is_array($row) ? $row : [] as $status => $count) {
            if (isset($counts[$status])) {
                $counts[$status] = (int) $count;
            }
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>|null null when the review does not exist or its product is not in this shop
     */
    public function find(int $idReview, int $idShop, int $idLang): ?array
    {
        $row = $this->db->getRow(
            'SELECT ' . self::columns(self::MAX_CONTENT_LENGTH) . ', pc.`id_guest`'
            . self::from($idShop)
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON (pl.`id_product` = pc.`id_product` AND pl.`id_lang` = ' . $idLang
            . ' AND pl.`id_shop` = ' . $idShop . ')'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = pc.`id_customer`)'
            . ' WHERE pc.`id_product_comment` = ' . $idReview . ' AND pc.`deleted` = 0',
            false
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Grades per criterion, with the criterion name in the given language.
     *
     * @return list<array<string, mixed>>
     */
    public function grades(int $idReview, int $idLang): array
    {
        $rows = $this->db->executeS(
            'SELECT g.`id_product_comment_criterion`, g.`grade`, cl.`name`'
            . ' FROM `' . _DB_PREFIX_ . 'product_comment_grade` g'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'product_comment_criterion_lang` cl ON (cl.`id_product_comment_criterion` = g.`id_product_comment_criterion`'
            . ' AND cl.`id_lang` = ' . $idLang . ')'
            . ' WHERE g.`id_product_comment` = ' . $idReview
            . ' ORDER BY g.`id_product_comment_criterion` ASC'
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Customers who reported the review as abusive (the table keeps no date), MAX_REPORTS at most.
     *
     * @return list<array<string, mixed>>
     */
    public function reports(int $idReview): array
    {
        $rows = $this->db->executeS(
            'SELECT r.`id_customer`, c.`firstname`, c.`lastname`'
            . ' FROM `' . _DB_PREFIX_ . 'product_comment_report` r'
            . ' LEFT JOIN `' . _DB_PREFIX_ . 'customer` c ON (c.`id_customer` = r.`id_customer`)'
            . ' WHERE r.`id_product_comment` = ' . $idReview
            . ' ORDER BY r.`id_customer` ASC'
            . ' LIMIT ' . self::MAX_REPORTS
        );

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * Votes of customers on whether the review was useful.
     *
     * @return array{useful: int, not_useful: int}
     */
    public function usefulness(int $idReview): array
    {
        $row = $this->db->getRow(
            'SELECT SUM(u.`usefulness` = 1) AS useful, SUM(u.`usefulness` = 0) AS not_useful'
            . ' FROM `' . _DB_PREFIX_ . 'product_comment_usefulness` u'
            . ' WHERE u.`id_product_comment` = ' . $idReview,
            false
        );

        return [
            'useful' => is_array($row) ? (int) ($row['useful'] ?? 0) : 0,
            'not_useful' => is_array($row) ? (int) ($row['not_useful'] ?? 0) : 0,
        ];
    }

    /**
     * Whether the review row is still there, in any shop.
     */
    public function exists(int $idReview): bool
    {
        return (int) $this->db->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product_comment` WHERE `id_product_comment` = ' . $idReview,
            false
        ) > 0;
    }

    // ---- Writes, used only when the installed module offers no class to make them (ProductCommentGateway) ----

    /**
     * Same statement as ProductCommentRepository::validate() of the module.
     */
    public function validate(int $idReview): bool
    {
        return $this->db->update('product_comment', ['validate' => 1], '`id_product_comment` = ' . $idReview);
    }

    public function deleteReports(int $idReview): bool
    {
        return $this->db->delete('product_comment_report', '`id_product_comment` = ' . $idReview);
    }

    /**
     * Deletes the rows that reference the review, then the review: this order also works on a schema with
     * foreign keys. The module's released versions (6.0.0 to 9.0.0) delete the review first; its development
     * branch has switched to the children first for that reason.
     *
     * In a transaction: a failure puts everything back, so a review never stays online without its
     * grades and votes (nothing could restore them: moderation is not in the history).
     */
    public function delete(int $idReview): bool
    {
        if (!$this->db->execute('START TRANSACTION')) {
            return false;
        }
        $where = '`id_product_comment` = ' . $idReview;
        $deleted = false;
        try {
            $deleted = $this->db->delete('product_comment_grade', $where)
                && $this->db->delete('product_comment_report', $where)
                && $this->db->delete('product_comment_usefulness', $where)
                && $this->db->delete('product_comment', $where)
                && $this->db->execute('COMMIT');
        } finally {
            // Also when a statement throws, as Db does in debug mode.
            if (!$deleted) {
                $this->db->execute('ROLLBACK');
            }
        }

        return $deleted;
    }

    /**
     * Reviews of the products of the shop: a product not associated with it hides its reviews.
     */
    private static function from(int $idShop): string
    {
        return ' FROM `' . _DB_PREFIX_ . 'product_comment` pc'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'product_shop` ps ON (ps.`id_product` = pc.`id_product` AND ps.`id_shop` = ' . $idShop . ')';
    }

    private static function columns(int $contentLength): string
    {
        return 'pc.`id_product_comment`, pc.`id_product`, pc.`id_customer`, pc.`title`, pc.`customer_name`, pc.`grade`, pc.`validate`, pc.`date_add`,'
            . ' SUBSTRING(pc.`content`, 1, ' . $contentLength . ') AS content, CHAR_LENGTH(pc.`content`) AS content_length,'
            . ' pl.`name` AS product_name, c.`firstname`, c.`lastname`, c.`email`,'
            . ' (SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product_comment_report` r WHERE r.`id_product_comment` = pc.`id_product_comment`) AS report_count';
    }

    private static function conditions(ReviewFilter $filter, bool $withStatus): string
    {
        $conditions = ['pc.`deleted` = 0'];
        if ($withStatus && null !== $filter->status) {
            $conditions[] = match ($filter->status) {
                ReviewStatus::PENDING => 'pc.`validate` = 0',
                ReviewStatus::VALIDATED => 'pc.`validate` <> 0',
                ReviewStatus::REPORTED => 'EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'product_comment_report` r WHERE r.`id_product_comment` = pc.`id_product_comment`)',
            };
        }
        if (null !== $filter->idProduct) {
            $conditions[] = 'pc.`id_product` = ' . $filter->idProduct;
        }
        if (null !== $filter->gradeMin) {
            $conditions[] = 'pc.`grade` >= ' . self::number($filter->gradeMin);
        }
        if (null !== $filter->gradeMax) {
            $conditions[] = 'pc.`grade` <= ' . self::number($filter->gradeMax);
        }
        if (null !== $filter->from) {
            $conditions[] = 'pc.`date_add` >= \'' . pSQL($filter->from) . '\'';
        }
        if (null !== $filter->to) {
            $conditions[] = 'pc.`date_add` <= \'' . pSQL($filter->to) . '\'';
        }

        return ' WHERE ' . implode(' AND ', $conditions);
    }

    /**
     * A float as SQL, whatever the locale, without rounding it to the grade shown: pc.grade keeps the
     * unrounded average (4.3333...), so grade_min 4.334 must leave that review out.
     */
    private static function number(float $value): string
    {
        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }
}
