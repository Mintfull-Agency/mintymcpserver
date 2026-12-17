<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\ProductComment;

use Mintfull\MintyMcpServer\Exception\NotFoundException;
use Mintfull\MintyMcpServer\Exception\ToolException;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\ProductComment\ModerationAction;
use Mintfull\MintyMcpServer\ProductComment\ProductCommentGateway;
use Mintfull\MintyMcpServer\ProductComment\ProductCommentRepository;
use Mintfull\MintyMcpServer\ProductComment\ProductCommentService;
use Mintfull\MintyMcpServer\ProductComment\ReviewFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class ProductCommentServiceTest extends TestCase
{
    private ProductCommentRepository&MockObject $repository;
    private ProductCommentGateway&MockObject $gateway;
    private ModuleLogger&MockObject $logger;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ProductCommentRepository::class);
        $this->gateway = $this->createMock(ProductCommentGateway::class);
        $this->logger = $this->createMock(ModuleLogger::class);
    }

    public function testSearch_WithoutPersonalData_MasksNamesAndEmail(): void
    {
        $this->repository->method('search')->willReturn(['total' => 1, 'counts' => ['pending' => 1, 'validated' => 0, 'reported' => 1], 'rows' => [self::row()]]);

        $result = $this->service()->search(new ReviewFilter(), 1, 1, 20, 0, false);

        $review = $result['reviews'][0];
        self::assertTrue($result['personal_data_masked']);
        self::assertSame('J. D.', $review['author_name']);
        self::assertSame('J. D.', $review['customer']['name']);
        self::assertSame('j***@e***.test', $review['customer']['email']);
        self::assertSame(['pending' => 1, 'validated' => 0, 'reported' => 1], $result['counts_by_status']);
        self::assertArrayHasKey('untrusted_text_notice', $result);
    }

    public function testSearch_WithPersonalData_ShowsNamesAndEmail(): void
    {
        $this->repository->method('search')->willReturn(['total' => 1, 'counts' => ['pending' => 1, 'validated' => 0, 'reported' => 1], 'rows' => [self::row()]]);

        $review = $this->service()->search(new ReviewFilter(), 1, 1, 20, 0, true)['reviews'][0];

        self::assertSame('Jane Doe', $review['author_name']);
        self::assertSame(['id_customer' => 4, 'name' => 'Jane Doe', 'email' => 'jane@example.test', 'account_deleted' => false], $review['customer']);
    }

    public function testSearch_Row_IsPresentedWithItsStatusAndProduct(): void
    {
        $this->repository->method('search')->willReturn(['total' => 1, 'counts' => ['pending' => 1, 'validated' => 0, 'reported' => 1], 'rows' => [self::row(['content_length' => '900'])]]);

        $review = $this->service()->search(new ReviewFilter(), 1, 1, 20, 0, false)['reviews'][0];

        self::assertSame(7, $review['id_product_comment']);
        self::assertSame(['id_product' => 12, 'name' => 'Mug'], $review['product']);
        self::assertSame('pending', $review['status']);
        self::assertFalse($review['validated']);
        self::assertSame(2, $review['report_count']);
        self::assertSame(4.5, $review['grade']);
        self::assertTrue($review['content_truncated']);
    }

    public function testSearch_Guest_HasNoCustomer(): void
    {
        $this->repository->method('search')->willReturn(['total' => 1, 'counts' => ['pending' => 1, 'validated' => 0, 'reported' => 1], 'rows' => [self::row(['id_customer' => '0', 'firstname' => null, 'lastname' => null, 'email' => null])]]);

        $review = $this->service()->search(new ReviewFilter(), 1, 1, 20, 0, false)['reviews'][0];

        self::assertNull($review['customer']);
        self::assertSame('J. D.', $review['author_name']);
    }

    public function testGet_ReportersAreMaskedWithoutPersonalData(): void
    {
        $this->repository->method('find')->willReturn(self::row());
        $this->repository->method('grades')->willReturn([['id_product_comment_criterion' => '1', 'name' => 'Quality', 'grade' => '4']]);
        $this->repository->method('reports')->willReturn([['id_customer' => '9', 'firstname' => 'John', 'lastname' => 'Smith']]);
        $this->repository->method('usefulness')->willReturn(['useful' => 3, 'not_useful' => 1]);

        $review = $this->service()->get(7, 1, 1, false);

        self::assertSame([['id_product_comment_criterion' => 1, 'name' => 'Quality', 'grade' => 4]], $review['criteria']);
        self::assertSame([['id_customer' => 9, 'name' => 'J. S.']], $review['reports']);
        self::assertSame(['useful' => 3, 'not_useful' => 1], $review['usefulness']);
        self::assertFalse($review['guest']);
    }

    public function testGet_ReviewOutsideTheShop_IsNotFound(): void
    {
        $this->repository->method('find')->willReturn(null);

        $this->expectException(NotFoundException::class);

        $this->service()->get(7, 2, 1, true);
    }

    /**
     * @return iterable<string, array{ModerationAction}>
     */
    public static function actions(): iterable
    {
        yield 'validate' => [ModerationAction::VALIDATE];
        yield 'reject' => [ModerationAction::REJECT];
        yield 'clear reports' => [ModerationAction::CLEAR_REPORTS];
    }

    #[DataProvider('actions')]
    public function testModerate_DryRun_WritesNothing(ModerationAction $action): void
    {
        $this->repository->method('find')->willReturn(self::row());
        $this->gateway->expects(self::never())->method(self::anything());

        $result = $this->service()->moderate(7, $action, true, 1, 1, 3, false);

        self::assertTrue($result['dry_run']);
        self::assertSame($action->value, $result['action']);
        self::assertNotEmpty($result['what_happens']);
        self::assertSame('J. D.', $result['review']['author_name']);
    }

    public function testModerate_Validate_GoesThroughTheModule(): void
    {
        $this->repository->method('find')->willReturn(self::row());
        $this->gateway->expects(self::once())->method('validate')->with(7)->willReturn(ProductCommentGateway::VIA_MODULE_REPOSITORY);

        $result = $this->service()->moderate(7, ModerationAction::VALIDATE, false, 1, 1, 3, false);

        self::assertTrue($result['changed']);
        self::assertSame(['status' => 'pending', 'report_count' => 2], $result['before']);
        self::assertSame(['status' => 'validated', 'report_count' => 2], $result['after']);
        self::assertSame(ProductCommentGateway::VIA_MODULE_REPOSITORY, $result['written_through']);
        self::assertFalse($result['undoable']);
    }

    public function testModerate_ValidateAnApprovedReview_ChangesNothing(): void
    {
        $this->repository->method('find')->willReturn(self::row(['validate' => '1']));
        $this->gateway->expects(self::never())->method('validate');

        $result = $this->service()->moderate(7, ModerationAction::VALIDATE, false, 1, 1, 3, false);

        self::assertFalse($result['changed']);
    }

    public function testModerate_ClearReportsWithoutReport_ChangesNothing(): void
    {
        $this->repository->method('find')->willReturn(self::row(['report_count' => '0']));
        $this->gateway->expects(self::never())->method('clearReports');

        self::assertFalse($this->service()->moderate(7, ModerationAction::CLEAR_REPORTS, false, 1, 1, 3, false)['changed']);
    }

    public function testModerate_ClearReports_KeepsTheStatus(): void
    {
        $this->repository->method('find')->willReturn(self::row(['validate' => '1']));
        $this->gateway->expects(self::once())->method('clearReports')->with(7)->willReturn(ProductCommentGateway::VIA_SQL);

        $result = $this->service()->moderate(7, ModerationAction::CLEAR_REPORTS, false, 1, 1, 3, false);

        self::assertSame(['status' => 'validated', 'report_count' => 0], $result['after']);
    }

    public function testModerate_Reject_DeletesTheReview(): void
    {
        $this->repository->method('find')->willReturn(self::row());
        $this->gateway->expects(self::once())->method('delete')->with(7)->willReturn(ProductCommentGateway::VIA_LEGACY_OBJECT);

        $result = $this->service()->moderate(7, ModerationAction::REJECT, false, 1, 1, 3, false);

        self::assertSame(['deleted' => true], $result['after']);
    }

    public function testModerate_ModuleFailure_IsLoggedAndReported(): void
    {
        $this->repository->method('find')->willReturn(self::row());
        $this->gateway->method('delete')->willThrowException(new \RuntimeException('Cannot delete or update a parent row'));
        $this->logger->expects(self::once())->method('error')
            ->with(self::stringContains('reject of review 7 failed'), self::arrayHasKey('id_product_comment'), 3);

        $this->expectException(ToolException::class);

        $this->service()->moderate(7, ModerationAction::REJECT, false, 1, 1, 3, false);
    }

    public function testModerate_ReviewOutsideTheShop_IsNotFound(): void
    {
        $this->repository->method('find')->willReturn(null);
        $this->gateway->expects(self::never())->method(self::anything());

        $this->expectException(NotFoundException::class);

        $this->service()->moderate(7, ModerationAction::REJECT, false, 2, 1, 3, true);
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function displayNames(): iterable
    {
        yield 'masked' => ['Jane Doe', false, 'J. D.'];
        yield 'masked, last name first' => ['DUPONT Jean', false, 'D. J.'];
        yield 'masked, several words and spaces' => ["  jane   mary\tdoe ", false, 'J. M. D.'];
        yield 'one word' => ['Jane', false, 'J.'];
        yield 'e-mail address' => ['jane.doe@example.test', false, '***'];
        yield 'e-mail address within a name' => ['Jane jane@example.test', false, '***'];
        yield 'unicode' => ['élodie Ñúñez', false, 'É. Ñ.'];
        yield 'unicode, one word' => ['Øyvind', false, 'Ø.'];
        yield 'revealed' => ['Jane Doe', true, 'Jane Doe'];
        yield 'e-mail address revealed' => ['jane@example.test', true, 'jane@example.test'];
        yield 'empty' => ['  ', false, ''];
    }

    #[DataProvider('displayNames')]
    public function testDisplayName_WithoutPersonalData_KeepsOnlyInitials(string $name, bool $reveal, string $expected): void
    {
        self::assertSame($expected, ProductCommentService::displayName($name, $reveal));
    }

    private function service(): ProductCommentService
    {
        return new ProductCommentService($this->repository, $this->gateway, $this->logger);
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private static function row(array $override = []): array
    {
        return $override + [
            'id_product_comment' => '7',
            'id_product' => '12',
            'id_customer' => '4',
            'title' => 'Great mug',
            'customer_name' => 'Jane Doe',
            'grade' => '4.5',
            'validate' => '0',
            'date_add' => '2026-11-20 10:00:00',
            'content' => 'Keeps the coffee hot.',
            'content_length' => '21',
            'product_name' => 'Mug',
            'firstname' => 'Jane',
            'lastname' => 'Doe',
            'email' => 'jane@example.test',
            'report_count' => '2',
        ];
    }
}
