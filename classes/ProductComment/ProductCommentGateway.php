<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\ProductComment;

use Mintfull\MintyMcpServer\Log\ModuleLogger;

/**
 * Moderates a review through the classes of the installed productcomments module, as its configuration
 * page does, so that the module's hooks (actionObjectProductCommentValidateAfter) and its own rules run:
 *
 * - from version 6 (PrestaShop 8.1.7 and later ship 7, 8 or 9): the "product_comment_repository" service,
 *   with the Doctrine entity PrestaShop\Module\ProductComment\Entity\ProductComment;
 * - version 5 (PrestaShop 8.1.0 to 8.1.6): the legacy ProductComment ObjectModel of the module;
 * - neither available: the same SQL statements, in ProductCommentRepository (logged as a warning).
 *
 * None of these writes goes through a core ObjectModel: the history cannot capture them.
 */
class ProductCommentGateway
{
    public const VIA_MODULE_REPOSITORY = 'productcomments repository';
    public const VIA_LEGACY_OBJECT = 'productcomments ProductComment class';
    public const VIA_SQL = 'SQL';

    private const SERVICE = 'product_comment_repository';
    private const REPOSITORY_METHODS = ['find', 'validate', 'deleteReports', 'delete'];

    private object|false|null $moduleRepository = null;

    public function __construct(
        private readonly ProductCommentRepository $repository,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * @return string how the write was made (one of the VIA_* constants)
     */
    public function validate(int $idReview): string
    {
        $repository = $this->moduleRepository();
        if (null !== $repository) {
            $this->assertDone($repository->validate($this->entity($repository, $idReview), 1), $idReview, 'validate');

            return self::VIA_MODULE_REPOSITORY;
        }
        $legacy = $this->legacyComment($idReview);
        if (null !== $legacy) {
            $this->assertDone($legacy->validate('1'), $idReview, 'validate');

            return self::VIA_LEGACY_OBJECT;
        }
        $this->assertDone($this->repository->validate($idReview), $idReview, 'validate');

        return self::VIA_SQL;
    }

    public function clearReports(int $idReview): string
    {
        // A review without reports is never sent here: a false result would only mean nothing was deleted.
        $repository = $this->moduleRepository();
        if (null !== $repository) {
            $repository->deleteReports($idReview);

            return self::VIA_MODULE_REPOSITORY;
        }
        if (null !== $this->legacyComment($idReview)) {
            \ProductComment::deleteReports($idReview);

            return self::VIA_LEGACY_OBJECT;
        }
        $this->assertDone($this->repository->deleteReports($idReview), $idReview, 'clear_reports');

        return self::VIA_SQL;
    }

    public function delete(int $idReview): string
    {
        $repository = $this->moduleRepository();
        if (null !== $repository) {
            // Returns nothing and throws on failure (Doctrine).
            $repository->delete($this->entity($repository, $idReview));

            return self::VIA_MODULE_REPOSITORY;
        }
        $legacy = $this->legacyComment($idReview);
        if (null !== $legacy) {
            // The legacy delete() also deletes the grades, reports and usefulness votes; its result is false
            // when one of those tables had no row, so the review itself is checked instead.
            $legacy->delete();
            $this->assertDone(!$this->repository->exists($idReview), $idReview, 'reject');

            return self::VIA_LEGACY_OBJECT;
        }
        $this->assertDone($this->repository->delete($idReview), $idReview, 'reject');

        return self::VIA_SQL;
    }

    /**
     * The module's repository service, when the installed version has one that moderates (6 and later).
     */
    protected function moduleRepository(): ?object
    {
        if (null === $this->moduleRepository) {
            $this->moduleRepository = false;
            try {
                $module = \Module::getInstanceByName(ProductCommentsModule::NAME);
                $service = $module instanceof \Module ? $module->get(self::SERVICE) : null;
                if (is_object($service) && [] === array_filter(self::REPOSITORY_METHODS, static fn (string $method): bool => !method_exists($service, $method))) {
                    $this->moduleRepository = $service;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Product reviews: the productcomments repository service is not available, the legacy class or SQL is used', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return false === $this->moduleRepository ? null : $this->moduleRepository;
    }

    /**
     * The module's legacy ObjectModel (version 5), loaded from the module as its configuration page does.
     */
    protected function legacyComment(int $idReview): ?object
    {
        if (!class_exists('ProductComment', false)) {
            $file = _PS_MODULE_DIR_ . ProductCommentsModule::NAME . '/ProductComment.php';
            if (!is_file($file)) {
                $this->logger->warning('Product reviews: no productcomments class to moderate with, the module tables are written directly', [
                    'id_product_comment' => $idReview,
                ]);

                return null;
            }
            require_once $file;
        }
        if (!is_subclass_of('ProductComment', \ObjectModel::class)) {
            return null;
        }
        $comment = new \ProductComment($idReview);

        return \Validate::isLoadedObject($comment) ? $comment : null;
    }

    private function entity(object $repository, int $idReview): object
    {
        $entity = $repository->find($idReview);
        if (!is_object($entity)) {
            throw new \RuntimeException(sprintf('The productcomments repository did not find review %d.', $idReview));
        }

        return $entity;
    }

    private function assertDone(mixed $result, int $idReview, string $action): void
    {
        if (false === $result) {
            throw new \RuntimeException(sprintf('The productcomments module could not %s review %d.', str_replace('_', ' ', $action), $idReview));
        }
    }
}
