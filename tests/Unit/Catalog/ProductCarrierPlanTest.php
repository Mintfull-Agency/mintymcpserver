<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Tests\Unit\Catalog;

use Mintfull\MintyMcpServer\Catalog\ProductCarrierPlan;
use Mintfull\MintyMcpServer\Exception\InvalidArgumentsException;
use Mintfull\MintyMcpServer\Exception\NotFoundException;
use PHPUnit\Framework\TestCase;

final class ProductCarrierPlanTest extends TestCase
{
    /**
     * Home delivery (reference 1), Colissimo (reference 2, edited: id 12 now, id 2 before), Express (reference 3, disabled),
     * Courier (reference 4, enabled on another shop only).
     */
    private const HOME = ['id' => 1, 'id_reference' => 1, 'name' => 'Home delivery', 'active' => true, 'on_shop' => true];
    private const COLISSIMO = ['id' => 12, 'id_reference' => 2, 'name' => 'Colissimo', 'active' => true, 'on_shop' => true];
    private const EXPRESS = ['id' => 3, 'id_reference' => 3, 'name' => 'Express', 'active' => false, 'on_shop' => true];
    private const COURIER = ['id' => 4, 'id_reference' => 4, 'name' => 'Courier', 'active' => true, 'on_shop' => false];
    private const KNOWN = [1 => self::HOME, 2 => self::COLISSIMO, 3 => self::EXPRESS, 4 => self::COURIER];

    public function testDesignations_IdsDigitsAndNames_AreKeptOnceInOrder(): void
    {
        self::assertSame([12, 'Colissimo', 4], ProductCarrierPlan::designations([12, ' Colissimo ', '4', 12]));
        self::assertSame(['Colissimo'], ProductCarrierPlan::designations('Colissimo'));
        self::assertSame([], ProductCarrierPlan::designations(null));
    }

    /**
     * @dataProvider invalidDesignations
     */
    public function testDesignations_InvalidValue_Throws(mixed $raw): void
    {
        $this->expectException(InvalidArgumentsException::class);
        ProductCarrierPlan::designations($raw);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidDesignations(): array
    {
        return [
            'zero id' => [[0]],
            'empty name' => [['  ']],
            'object' => [[['id' => 3]]],
            'float' => [[1.5]],
            'too many' => [range(1, ProductCarrierPlan::MAX_DESIGNATIONS + 1)],
        ];
    }

    public function testResolve_IdOldIdAndName_GiveOneCarrierPerReference(): void
    {
        $resolved = ProductCarrierPlan::resolve(
            [self::HOME, self::COLISSIMO, self::EXPRESS],
            // 2 is the id Colissimo had before it was edited; "colissimo" names it too.
            [2, 'colissimo', 'HOME DELIVERY'],
            [2 => 2]
        );

        self::assertSame([self::COLISSIMO, self::HOME], $resolved);
    }

    public function testResolve_UnknownCarrier_ListsTheCarriersOfTheShop(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage('No carrier 99, "Chronopost" on this shop.');

        try {
            ProductCarrierPlan::resolve([self::HOME, self::COLISSIMO], [1, 99, 'Chronopost'], [1 => 1]);
        } catch (NotFoundException $e) {
            self::assertStringContainsString('Home delivery (id 1), Colissimo (id 12)', (string) $e->hint());
            throw $e;
        }
    }

    public function testResolve_CarrierOfAnotherShop_IsNotFound(): void
    {
        // Id 5 exists (reference 5) but is not one of the carriers of this shop.
        $this->expectException(NotFoundException::class);
        ProductCarrierPlan::resolve([self::HOME], [5], [5 => 5]);
    }

    public function testResolve_NameOfSeveralCarriers_AsksForTheId(): void
    {
        $this->expectException(InvalidArgumentsException::class);
        $this->expectExceptionMessage('Several carriers of this shop are named "Colissimo" (ids 12, 20)');

        ProductCarrierPlan::resolve([self::COLISSIMO, ['id' => 20, 'id_reference' => 20, 'name' => 'Colissimo', 'active' => true, 'on_shop' => true]], ['Colissimo'], []);
    }

    public function testPlan_SetOnProductsWithoutCarrier_RestrictsThemAndSaysSo(): void
    {
        // 10 and 11: none ticked (every carrier); 12: already home delivery only.
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::SET, [10, 11, 12], [10 => [], 12 => [1]], [self::HOME], self::KNOWN);

        self::assertSame([10 => [1], 11 => [1]], $plan->after);
        self::assertCount(1, $plan->notes);
        self::assertStringContainsString('2 products had no enabled carrier ticked (none, or only disabled ones), so every carrier of the shop was offered', $plan->notes[0]);
        self::assertStringContainsString('(ids 10,11)', $plan->notes[0]);
    }

    public function testPlan_AddKeepsTheCarriersAlreadyTicked(): void
    {
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::ADD, [10, 11], [10 => [1], 11 => [1, 2]], [self::COLISSIMO], self::KNOWN);

        self::assertSame([10 => [1, 2]], $plan->after);
        self::assertSame([], $plan->notes);
    }

    public function testPlan_RemoveTheLastCarrier_KeepsItAndExplainsWhy(): void
    {
        // 10 keeps home delivery; 11 would have none left, which would accept every carrier, Colissimo included.
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::REMOVE, [10, 11, 12], [10 => [1, 2], 11 => [2], 12 => [1]], [self::COLISSIMO], self::KNOWN);

        self::assertSame([10 => [1]], $plan->after);
        self::assertCount(1, $plan->notes);
        self::assertStringContainsString('1 products keep their carriers: removing Colissimo would leave no enabled carrier ticked', $plan->notes[0]);
        self::assertStringContainsString('clear_carriers', $plan->notes[0]);
        self::assertStringContainsString('(ids 11)', $plan->notes[0]);
    }

    public function testPlan_Clear_OpensTheProductsToEveryCarrier(): void
    {
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::CLEAR, [10, 11], [10 => [1, 2]], [], self::KNOWN);

        self::assertSame([10 => []], $plan->after);
        self::assertCount(1, $plan->notes);
        self::assertStringContainsString('1 products have no enabled carrier ticked (none, or only disabled ones): every carrier of the shop is offered for them (ids 10)', $plan->notes[0]);
    }

    public function testPlan_DisabledCarrierAlone_OpensTheProductsToEveryCarrier(): void
    {
        // The core leaves disabled carriers out of a product's list (Carrier::getAvailableCarrierList()): none left, all accepted.
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::SET, [10, 11], [10 => [1], 11 => [1]], [self::EXPRESS], self::KNOWN);

        self::assertSame([10 => [3], 11 => [3]], $plan->after);
        self::assertCount(2, $plan->notes);
        self::assertStringContainsString('Express is disabled in Shipping > Carriers: a disabled carrier is offered nowhere', $plan->notes[0]);
        self::assertStringContainsString('a product with only disabled carriers ticked accepts every carrier of the shop', $plan->notes[0]);
        self::assertStringContainsString('After this, 2 products have no enabled carrier ticked (none, or only disabled ones): every carrier', $plan->notes[1]);
    }

    public function testPlan_RemovingTheLastEnabledCarrier_KeepsIt(): void
    {
        // Express alone would be left out by the core: the product would accept every carrier, home delivery included.
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::REMOVE, [10], [10 => [1, 3]], [self::HOME], self::KNOWN);

        self::assertSame([], $plan->after);
        self::assertCount(1, $plan->notes);
        self::assertStringContainsString('1 products keep their carriers: removing Home delivery would leave no enabled carrier ticked', $plan->notes[0]);
    }

    public function testPlan_RemovingFromAProductWithOnlyDisabledCarriers_IsDoneWithoutNote(): void
    {
        // Express alone is ignored already: the product accepted every carrier before and still does.
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::REMOVE, [10], [10 => [3]], [self::EXPRESS], self::KNOWN);

        self::assertSame([10 => []], $plan->after);
        self::assertSame([], $plan->notes);
    }

    public function testPlan_SetOnProductsWithOnlyDisabledCarriers_SaysTheyAcceptedEveryCarrier(): void
    {
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::SET, [10], [10 => [3]], [self::HOME], self::KNOWN);

        self::assertSame([10 => [1]], $plan->after);
        self::assertCount(1, $plan->notes);
        self::assertStringContainsString('1 products had no enabled carrier ticked (none, or only disabled ones)', $plan->notes[0]);
    }

    public function testPlan_LeavingOnlyCarriersOfAnotherShop_WarnsThatTheProductsCannotBeOrdered(): void
    {
        // Courier is enabled but not on this shop: the core intersects the product's list with the carriers of the shop.
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::REMOVE, [10, 11], [10 => [1, 4], 11 => [1, 2, 4]], [self::HOME], self::KNOWN);

        self::assertSame([10 => [4], 11 => [2, 4]], $plan->after);
        self::assertCount(1, $plan->notes);
        self::assertStringContainsString('After this, 1 products have only carriers of other shops among their enabled ones', $plan->notes[0]);
        self::assertStringContainsString('cannot be ordered here', $plan->notes[0]);
        self::assertStringContainsString('(ids 10)', $plan->notes[0]);
    }

    public function testAcceptsEveryCarrier_NoneOrOnlyDisabled_IsTrue(): void
    {
        self::assertTrue(ProductCarrierPlan::acceptsEveryCarrier([]));
        self::assertTrue(ProductCarrierPlan::acceptsEveryCarrier([['active' => false]]));
        self::assertFalse(ProductCarrierPlan::acceptsEveryCarrier([['active' => false], ['active' => true]]));
    }

    public function testPlan_ManyProducts_ListsFiftyIdsThenCounts(): void
    {
        $ids = range(1, 60);
        $plan = ProductCarrierPlan::plan(ProductCarrierPlan::ADD, $ids, [], [self::HOME], self::KNOWN);

        self::assertCount(60, $plan->after);
        self::assertStringContainsString(',50 and 10 more)', $plan->notes[0]);
    }

    public function testPrevious_GroupsTheProductsByTheirFormerCarriers(): void
    {
        $previous = ProductCarrierPlan::previous([10 => [2, 1], 11 => [], 13 => [1, 2]], [10, 11, 12, 13], self::KNOWN);

        self::assertSame([
            ['carrier_ids' => [1, 12], 'product_ids' => [10, 13]],
            ['carrier_ids' => [], 'product_ids' => [11, 12]],
        ], $previous);
    }
}
