<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductRedirect;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductRedirectTest extends TestCase
{
    public function testTypes_AreTheTenValuesOfPrestaShop81To92(): void
    {
        // RedirectType::AVAILABLE_REDIRECT_TYPES, identical in 8.1.0, 8.1.7, 9.0 and 9.2.
        self::assertSame(
            ['default', '404', '410', '200-displayed', '404-displayed', '410-displayed', '301-category', '302-category', '301-product', '302-product'],
            ProductRedirect::TYPES
        );
    }

    /**
     * @return iterable<string, array{string, int|null, int}>
     */
    public static function validProvider(): iterable
    {
        yield 'product redirect' => ['301-product', 12, 12];
        yield 'category redirect to a category' => ['302-category', 4, 4];
        // As RedirectOption accepts it: the front office then sends to the product's main category.
        yield 'category redirect without target' => ['301-category', null, 0];
        yield 'not found' => ['404', null, 0];
        yield 'gone, displayed' => ['410-displayed', null, 0];
        yield 'shop default' => ['default', null, 0];
    }

    #[DataProvider('validProvider')]
    public function testFromArguments_TypeAndTarget_AreKept(string $type, ?int $target, int $expected): void
    {
        $redirect = ProductRedirect::fromArguments($type, $target);

        self::assertSame($type, $redirect->type);
        self::assertSame($expected, $redirect->targetId);
    }

    /**
     * @return iterable<string, array{string, int|null, string}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'unknown type' => ['308-product', 3, 'must be one of'];
        yield 'product redirect without target' => ['301-product', null, 'needs redirect_target_id'];
        yield 'target with a 404' => ['404', 7, 'sends nobody anywhere'];
        yield 'target with the shop default' => ['default', 7, 'sends nobody anywhere'];
    }

    #[DataProvider('invalidProvider')]
    public function testFromArguments_InconsistentArguments_AreRefused(string $type, ?int $target, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        ProductRedirect::fromArguments($type, $target);
    }

    /**
     * @return iterable<string, array{string, int, int, array{active: bool, root?: bool}|null, string}>
     */
    public static function badTargetProvider(): iterable
    {
        yield 'the product itself' => ['301-product', 5, 5, ['active' => true], 'cannot redirect to itself'];
        yield 'product of another shop' => ['301-product', 9, 5, null, 'Product #9 does not exist in this shop'];
        yield 'disabled product' => ['302-product', 9, 5, ['active' => false], 'Product #9 is disabled'];
        yield 'unknown category' => ['301-category', 40, 5, null, 'Category #40 does not exist in this shop'];
        yield 'disabled category' => ['301-category', 40, 5, ['active' => false, 'root' => false], 'Category #40 is disabled'];
        yield 'root category' => ['301-category', 1, 5, ['active' => true, 'root' => true], 'root category'];
    }

    /**
     * @param array{active: bool, root?: bool}|null $target
     */
    #[DataProvider('badTargetProvider')]
    public function testAssertTarget_UnusableTarget_IsRefused(string $type, int $targetId, int $idProduct, ?array $target, string $message): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage($message);

        ProductRedirect::fromArguments($type, $targetId)->assertTarget($idProduct, $target);
    }

    public function testAssertTarget_EnabledTargetOrNoTarget_IsAccepted(): void
    {
        ProductRedirect::fromArguments('301-product', 9)->assertTarget(5, ['active' => true, 'root' => false]);
        ProductRedirect::fromArguments('301-category', 2)->assertTarget(5, ['active' => true, 'root' => false]);
        // While the product is created, it has no id yet: any enabled product is a valid target.
        ProductRedirect::fromArguments('301-product', 9)->assertTarget(0, ['active' => true]);
        ProductRedirect::fromArguments('301-category', null)->assertTarget(5, null);
        $this->addToAssertionCount(4);
    }

    /**
     * @return iterable<string, array{array{active: bool, root?: bool}|null, string}>
     */
    public static function unreachableMainCategoryProvider(): iterable
    {
        yield 'not on the shop' => [null, 'is not on this shop'];
        yield 'disabled' => [['active' => false, 'root' => false], 'is disabled'];
        yield 'root' => [['active' => true, 'root' => true], 'is a root category'];
    }

    /**
     * @param array{active: bool, root?: bool}|null $category
     */
    #[DataProvider('unreachableMainCategoryProvider')]
    public function testAssertMainCategory_UnreachableMainCategory_IsRefused(?array $category, string $reason): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('The main category of the product (#8) ' . $reason . ': with 301-category and no redirect_target_id');

        ProductRedirect::fromArguments('301-category', null)->assertMainCategory(8, $category);
    }

    public function testAssertMainCategory_ReachableOrNotUsed_IsAccepted(): void
    {
        ProductRedirect::fromArguments('302-category', null)->assertMainCategory(8, ['active' => true, 'root' => false]);
        // A target category, a product or an error page: the main category is not where visitors go.
        ProductRedirect::fromArguments('301-category', 4)->assertMainCategory(8, null);
        ProductRedirect::fromArguments('301-product', 9)->assertMainCategory(8, null);
        ProductRedirect::fromArguments('404', null)->assertMainCategory(8, null);
        $this->addToAssertionCount(4);
        self::assertTrue(ProductRedirect::fromArguments('301-category', null)->goesToMainCategory());
        self::assertFalse(ProductRedirect::fromArguments('301-category', 4)->goesToMainCategory());
    }

    /**
     * @return iterable<string, array{string, int, array{active: bool, root?: bool}|null, ?string}>
     */
    public static function mainCategoryNoteProvider(): iterable
    {
        yield 'main category disabled' => ['301-category', 0, ['active' => false, 'root' => false], 'the new one (#8) is disabled'];
        yield 'main category not on the shop' => ['302-category', 0, null, 'the new one (#8) is not on this shop'];
        yield 'main category is a root' => ['301-category', 0, ['active' => true, 'root' => true], 'the new one (#8) is a root category'];
        yield 'main category reachable' => ['301-category', 0, ['active' => true, 'root' => false], null];
        // Visitors go to a given category or product, or get an error page: the main category does not matter.
        yield 'target category' => ['301-category', 4, null, null];
        yield 'product redirect' => ['301-product', 9, null, null];
        yield 'error page' => ['404', 0, null, null];
    }

    /**
     * @param array{active: bool, root?: bool}|null $category
     */
    #[DataProvider('mainCategoryNoteProvider')]
    public function testMainCategoryNote_NewMainCategory_NotesOnlyWhenTheRedirectBreaks(string $type, int $targetId, ?array $category, ?string $expected): void
    {
        $note = ProductRedirect::mainCategoryNote($type, $targetId, 8, $category);

        if (null === $expected) {
            self::assertNull($note);
        } else {
            self::assertIsString($note);
            self::assertStringContainsString($expected, $note);
            self::assertStringContainsString('Its redirect ' . $type . ' goes to its main category', $note);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function effectiveProvider(): iterable
    {
        yield 'own type wins' => ['410', '301-category', '410'];
        yield 'default follows the shop' => ['default', '301-category', '301-category'];
        yield 'empty column follows the shop' => ['', '410', '410'];
        // GeneralConfiguration reads a missing setting as 404.
        yield 'shop setting missing' => ['default', '', '404'];
        yield 'shop setting itself default' => ['default', 'default', '404'];
    }

    #[DataProvider('effectiveProvider')]
    public function testEffective_ResolvesTheShopDefault(string $type, string $shopDefault, string $expected): void
    {
        self::assertSame($expected, ProductRedirect::effective($type, $shopDefault));
    }

    public function testDescribe_SaysWhatVisitorsGet(): void
    {
        self::assertSame('permanent redirect (301) to the main category of the product', ProductRedirect::describe('301-category', 0, '404'));
        self::assertSame('temporary redirect (302) to product #7', ProductRedirect::describe('302-product', 7, '404'));
        self::assertSame('the shop default (404): a "page not found" error page (HTTP 404)', ProductRedirect::describe('default', 0, '404'));
        self::assertStringContainsString('HTTP 410', ProductRedirect::describe('410-displayed', 0, '404'));
    }
}
