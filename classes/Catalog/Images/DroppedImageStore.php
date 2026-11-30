<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Catalog\Images;

use Db;

/**
 * Photos dropped in the back office, waiting for the agent to put them on products.
 *
 * Each photo belongs to the shop it was dropped for (id_shop): the agent of that shop
 * sees it, the others do not. Files live under upload/, shared by every server of the
 * shop (a pod's own disk is not). A photo is kept once attached, as it may go on several
 * products, and cleared after a while: KEEP_ATTACHED_DAYS once attached, KEEP_PENDING_DAYS
 * otherwise.
 *
 * The attachments column is a journal: an image is recorded unfinished as soon as its row
 * exists, then finished once it is complete. A request killed in between (time limit) leaves
 * an unfinished entry that the next call completes, instead of a half-made image.
 */
class DroppedImageStore
{
    public const TABLE = 'mintymcpserver_dropped_image';
    public const MAX_PENDING = 500;
    public const KEEP_PENDING_DAYS = 30;
    public const KEEP_ATTACHED_DAYS = 7;
    private const FOLDER = 'mintymcpserver/';

    public function __construct(
        private readonly ImagePreparer $preparer = new ImagePreparer(),
    ) {
    }

    public static function directory(): string
    {
        return _PS_UPLOAD_DIR_ . self::FOLDER;
    }

    /**
     * Prepares and keeps a photo dropped for a shop.
     *
     * @return array<string, mixed> the stored row
     *
     * @throws \InvalidArgumentException when it is not a picture, or the same file waits already
     * @throws \RuntimeException
     */
    public function add(string $uploadedFile, string $originalName, int $idEmployee, int $idShop): array
    {
        $this->purge();
        if ($this->countPending($idShop) >= self::MAX_PENDING) {
            throw new PhotoRejected('%count% photos are already waiting: have them attached, or delete some, before dropping more.', ['%count%' => self::MAX_PENDING]);
        }
        $directory = $this->ensureDirectory();

        $name = bin2hex(random_bytes(16));
        $file = $directory . $name . '.jpg';
        $originalName = mb_substr(self::relativeName($originalName), -255) ?: $name . '.jpg';
        try {
            $prepared = $this->preparer->prepare($uploadedFile, $file);
            if (self::isDroppedAgain($prepared['fingerprint'], $originalName, $this->pending($idShop))) {
                throw new PhotoRejected('Already dropped, as "%name%".', ['%name%' => $originalName]);
            }
            $this->preparer->writePreview($file, $directory . $name . '-preview.jpg');
        } catch (\Throwable $e) {
            $this->unlinkFiles($name);
            throw $e;
        }

        $inserted = Db::getInstance()->insert(self::TABLE, [
            'file' => pSQL($name),
            'original_name' => pSQL($originalName),
            'width' => $prepared['width'],
            'height' => $prepared['height'],
            'bytes' => (int) filesize($file),
            'fingerprint' => pSQL($prepared['fingerprint']->toString()),
            'id_employee' => $idEmployee,
            'id_shop' => $idShop,
            'attachments' => '[]',
            'date_add' => date('Y-m-d H:i:s'),
        ]);
        if (!$inserted) {
            $this->unlinkFiles($name);
            throw new \RuntimeException('The photo could not be recorded.');
        }

        return $this->get((int) Db::getInstance()->Insert_ID(), $idShop) ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $id, int $idShop): ?array
    {
        $row = Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_dropped_image` = ' . $id . ' AND `id_shop` = ' . $idShop);

        return is_array($row) && is_file($this->path($row)) ? $row : null;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, mixed>> by id; missing ids, and photos of other shops, are left out
     */
    public function getMany(array $ids, int $idShop): array
    {
        if ([] === $ids) {
            return [];
        }
        $rows = Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_shop` = ' . $idShop
            . ' AND `id_dropped_image` IN (' . implode(',', array_map('intval', $ids)) . ')') ?: [];
        $byId = [];
        foreach ($rows as $row) {
            if (is_file($this->path($row))) {
                $byId[(int) $row['id_dropped_image']] = $row;
            }
        }

        return $byId;
    }

    /**
     * Oldest first, the order they were dropped in.
     *
     * @return list<array<string, mixed>>
     */
    public function page(int $idShop, bool $includeAttached, int $offset, int $limit): array
    {
        $this->purge();

        return Db::getInstance()->executeS(sprintf(
            'SELECT * FROM `%s%s` WHERE `id_shop` = %d%s ORDER BY `id_dropped_image` LIMIT %d, %d',
            _DB_PREFIX_,
            self::TABLE,
            $idShop,
            $includeAttached ? '' : ' AND `date_attached` IS NULL',
            max(0, $offset),
            max(1, $limit)
        )) ?: [];
    }

    public function count(int $idShop, bool $includeAttached): int
    {
        return (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_shop` = ' . $idShop
            . ($includeAttached ? '' : ' AND `date_attached` IS NULL'));
    }

    public function countPending(int $idShop): int
    {
        return $this->count($idShop, false);
    }

    /**
     * The image exists on the product but is not complete yet: journaled before it is built.
     */
    public function startAttachment(int $id, int $idProduct, int $idImage): void
    {
        $this->saveAttachments($id, self::withAttachment($this->attachments($id), $idProduct, $idImage, false), false);
    }

    /**
     * The photo is on the product, as image $idImage (new, or one the product already showed).
     */
    public function recordAttachment(int $id, int $idProduct, int $idImage): void
    {
        $this->saveAttachments($id, self::withAttachment($this->attachments($id), $idProduct, $idImage, true), true);
    }

    /**
     * An unfinished image that no longer exists: the next attempt starts again.
     */
    public function forgetAttachment(int $id, int $idProduct, int $idImage): void
    {
        $attachments = array_values(array_filter(
            $this->attachments($id),
            static fn (array $a): bool => !($a['product_id'] === $idProduct && $a['image_id'] === $idImage && !$a['done'])
        ));
        $this->saveAttachments($id, $attachments, false);
    }

    public function delete(int $id, int $idShop): bool
    {
        $row = Db::getInstance()->getRow('SELECT `file` FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_dropped_image` = ' . $id . ' AND `id_shop` = ' . $idShop);
        if (!is_array($row)) {
            return false;
        }

        return $this->deleteRow($id, (string) $row['file']);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function path(array $row): string
    {
        return self::directory() . $row['file'] . '.jpg';
    }

    /**
     * @param array<string, mixed> $row
     */
    public function previewPath(array $row): string
    {
        return self::directory() . $row['file'] . '-preview.jpg';
    }

    /**
     * Clears the photos kept past their time, every shop. Cheap: one indexed query when nothing is due.
     */
    public function purge(): void
    {
        $rows = Db::getInstance()->executeS(sprintf(
            'SELECT `id_dropped_image`, `file` FROM `%s%s`
             WHERE (`date_attached` IS NOT NULL AND `date_attached` < DATE_SUB(NOW(), INTERVAL %d DAY))
                OR (`date_attached` IS NULL AND `date_add` < DATE_SUB(NOW(), INTERVAL %d DAY))',
            _DB_PREFIX_,
            self::TABLE,
            self::KEEP_ATTACHED_DAYS,
            self::KEEP_PENDING_DAYS
        )) ?: [];
        foreach ($rows as $row) {
            $this->deleteRow((int) $row['id_dropped_image'], (string) $row['file']);
        }
    }

    /**
     * Removes every file, for the uninstall.
     */
    public static function removeDirectory(): void
    {
        $directory = self::directory();
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if (is_file($directory . $entry)) {
                unlink($directory . $entry);
            }
        }
        rmdir($directory);
    }

    /**
     * Whether the same file waits already: same picture under the same name. The same
     * picture under another name is kept, as it may go on another product (one folder
     * per product); a product never shows it twice, the attachment skips it.
     *
     * @param list<array<string, mixed>> $pending rows with original_name and fingerprint
     */
    public static function isDroppedAgain(ImageFingerprint $picture, string $name, array $pending): bool
    {
        foreach ($pending as $row) {
            if ((string) $row['original_name'] === $name
                && $picture->isSameImageAs(ImageFingerprint::fromString((string) $row['fingerprint']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where a dropped photo went, from its attachments column. Entries of earlier versions,
     * without "done", are finished ones.
     *
     * @param array<string, mixed> $row
     *
     * @return list<array{product_id: int, image_id: int, done: bool}>
     */
    public static function attachmentsOf(array $row): array
    {
        $decoded = json_decode((string) ($row['attachments'] ?? '[]'), true);
        $attachments = [];
        foreach (is_array($decoded) ? $decoded : [] as $entry) {
            if (is_array($entry) && (int) ($entry['product_id'] ?? 0) > 0) {
                $attachments[] = [
                    'product_id' => (int) $entry['product_id'],
                    'image_id' => (int) ($entry['image_id'] ?? 0),
                    'done' => false !== ($entry['done'] ?? true),
                ];
            }
        }

        return $attachments;
    }

    /**
     * The image left unfinished on this product by an earlier call, if any.
     *
     * @param array<string, mixed> $row
     */
    public static function unfinishedImage(array $row, int $idProduct): ?int
    {
        foreach (self::attachmentsOf($row) as $attachment) {
            if ($attachment['product_id'] === $idProduct && !$attachment['done']) {
                return $attachment['image_id'];
            }
        }

        return null;
    }

    /**
     * @param list<array{product_id: int, image_id: int, done: bool}> $attachments
     *
     * @return list<array{product_id: int, image_id: int, done: bool}>
     */
    public static function withAttachment(array $attachments, int $idProduct, int $idImage, bool $done): array
    {
        foreach ($attachments as $index => $attachment) {
            if ($attachment['product_id'] === $idProduct && $attachment['image_id'] === $idImage) {
                $attachments[$index]['done'] = $attachment['done'] || $done;

                return $attachments;
            }
        }
        $attachments[] = ['product_id' => $idProduct, 'image_id' => $idImage, 'done' => $done];

        return $attachments;
    }

    /**
     * @return list<array{product_id: int, image_id: int, done: bool}>
     */
    private function attachments(int $id): array
    {
        $row = Db::getInstance()->getRow('SELECT `attachments` FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_dropped_image` = ' . $id);

        return is_array($row) ? self::attachmentsOf($row) : [];
    }

    /**
     * @param list<array{product_id: int, image_id: int, done: bool}> $attachments
     */
    private function saveAttachments(int $id, array $attachments, bool $attached): void
    {
        $fields = ['attachments' => pSQL((string) json_encode($attachments))];
        if ($attached) {
            $fields['date_attached'] = date('Y-m-d H:i:s');
        }
        Db::getInstance()->update(self::TABLE, $fields, '`id_dropped_image` = ' . $id);
    }

    private function deleteRow(int $id, string $file): bool
    {
        $this->unlinkFiles($file);

        return Db::getInstance()->delete(self::TABLE, '`id_dropped_image` = ' . $id);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pending(int $idShop): array
    {
        return Db::getInstance()->executeS('SELECT `original_name`, `fingerprint` FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE `id_shop` = ' . $idShop . ' AND `date_attached` IS NULL') ?: [];
    }

    private function ensureDirectory(): string
    {
        $directory = self::directory();
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('The folder of the dropped photos cannot be created.');
        }
        // No listing of the folder, as in every folder of the shop.
        if (!is_file($directory . 'index.php')) {
            file_put_contents($directory . 'index.php', "<?php\n\nheader('Location: ../');\nexit;\n");
        }
        // The photos are only served through the back office (shop and permission checks):
        // Apache refuses direct URLs. On nginx, deny /upload/mintymcpserver/ in the server block.
        if (!is_file($directory . '.htaccess')) {
            file_put_contents($directory . '.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n");
        }

        return $directory;
    }

    private function unlinkFiles(string $name): void
    {
        if ('' === $name) {
            return;
        }
        foreach ([$name . '.jpg', $name . '-preview.jpg'] as $file) {
            if (is_file(self::directory() . $file)) {
                unlink(self::directory() . $file);
            }
        }
    }

    /**
     * The name of the photo with the folders it was dropped in ("MINISAC26/face.jpg"):
     * they often name the product. Never a path on the server, only a label.
     */
    public static function relativeName(string $name): string
    {
        $parts = array_filter(
            array_map('trim', explode('/', str_replace('\\', '/', $name))),
            static fn (string $part): bool => '' !== $part && '.' !== $part && '..' !== $part
        );

        return implode('/', $parts);
    }
}
