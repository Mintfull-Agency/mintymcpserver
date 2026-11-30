<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\CatalogStructure;

/**
 * Reads product attachments (Catalog > Files). Files are not tied to a shop; the products listed are those of the shop.
 */
class AttachmentRepository extends SqlReader
{
    /**
     * @return list<array{id_attachment: int, name: string, description: string, file_name: string, mime: string, file_size: int, products_count: int}>
     */
    public function attachments(int $idShop, int $idLang, ?string $query, ?int $idProduct, int $limit, int $offset): array
    {
        $rows = $this->rows(
            'SELECT a.`id_attachment`, al.`name`, al.`description`, a.`file_name`, a.`mime`, a.`file_size`,'
            . ' (SELECT COUNT(*) FROM ' . self::table('product_attachment') . ' pa INNER JOIN ' . self::table('product_shop') . ' ps'
            . ' ON ps.`id_product` = pa.`id_product` AND ps.`id_shop` = ' . $idShop . ' WHERE pa.`id_attachment` = a.`id_attachment`) AS products_count'
            . $this->from($idLang, $query, $idProduct)
            . ' ORDER BY a.`id_attachment` LIMIT ' . $offset . ', ' . $limit
        );

        return array_map(static fn (array $row): array => [
            'id_attachment' => (int) $row['id_attachment'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'file_name' => (string) $row['file_name'],
            'mime' => (string) $row['mime'],
            'file_size' => (int) $row['file_size'],
            'products_count' => (int) $row['products_count'],
        ], $rows);
    }

    public function attachmentsCount(int $idLang, ?string $query, ?int $idProduct): int
    {
        return $this->count('SELECT COUNT(*)' . $this->from($idLang, $query, $idProduct));
    }

    /**
     * Products of the shop linked to these files, a few per file.
     *
     * @param list<int> $attachmentIds
     *
     * @return array<int, list<array{id_product: int, name: string}>> products by attachment id
     */
    public function products(array $attachmentIds, int $idShop, int $idLang, int $perAttachment): array
    {
        if ([] === $attachmentIds) {
            return [];
        }
        // One bounded branch per file: a file offered on thousands of products must not load them all.
        $branches = array_map(
            static fn (int $idAttachment): string => '(SELECT pa.`id_attachment`, pa.`id_product`, pl.`name` FROM ' . self::table('product_attachment') . ' pa'
                . ' INNER JOIN ' . self::table('product_shop') . ' ps ON ps.`id_product` = pa.`id_product` AND ps.`id_shop` = ' . $idShop
                . ' LEFT JOIN ' . self::table('product_lang') . ' pl ON pl.`id_product` = pa.`id_product` AND pl.`id_lang` = ' . $idLang . ' AND pl.`id_shop` = ' . $idShop
                . ' WHERE pa.`id_attachment` = ' . $idAttachment . ' ORDER BY pa.`id_product` LIMIT ' . $perAttachment . ')',
            array_values(array_unique(array_map('intval', $attachmentIds)))
        );
        $rows = $this->rows(implode(' UNION ALL ', $branches));
        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row['id_attachment'];
            if (count($result[$id] ?? []) < $perAttachment) {
                $result[$id][] = ['id_product' => (int) $row['id_product'], 'name' => (string) $row['name']];
            }
        }

        return $result;
    }

    private function from(int $idLang, ?string $query, ?int $idProduct): string
    {
        $where = ' WHERE 1';
        if (null !== $query && '' !== trim($query)) {
            $where .= ' AND (al.`name` LIKE ' . self::contains($query) . ' OR a.`file_name` LIKE ' . self::contains($query) . ')';
        }
        if (null !== $idProduct) {
            $where .= ' AND EXISTS (SELECT 1 FROM ' . self::table('product_attachment') . ' x WHERE x.`id_attachment` = a.`id_attachment` AND x.`id_product` = ' . $idProduct . ')';
        }

        return ' FROM ' . self::table('attachment') . ' a'
            . ' LEFT JOIN ' . self::table('attachment_lang') . ' al ON al.`id_attachment` = a.`id_attachment` AND al.`id_lang` = ' . $idLang
            . $where;
    }
}
